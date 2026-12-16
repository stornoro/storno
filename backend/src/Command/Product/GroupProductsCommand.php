<?php

declare(strict_types=1);

namespace App\Command\Product;

use App\Command\Support\CommandProgress;
use App\Entity\ProductAlias;
use App\Service\Product\LineHints;
use App\Service\Product\ProductNameNormalizer;
use App\Service\Product\ProductAliasService;
use App\Service\Product\ProductAutoCoder;
use App\Service\Product\ProductMergeRules;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Groups the products that existed before the grouping matcher: records every distinct line
 * text of a product as an alias, stores the match key, and merges the products of one company
 * whose texts compare as the same product (GroupingProductMatcher uses the same comparison).
 *
 * Codes: products with the same code and unit are merged whatever their names; two products
 * with different codes are never merged (printed as "kept apart: different codes"); a product
 * with a code survives a merge with products without one and keeps its code. No code is ever
 * changed, cleared or copied. A product that ends up grouping two or more line texts, has no code,
 * was never coded automatically and has no line on an outgoing document gets the next automatic
 * code (ProductAutoCoder); the dry run prints the codes it would give.
 *
 * Survivor of a group and the products never deleted: ProductMergeRules, shared with the AI
 * pass. Fields the survivor lacks, other than the code, are copied from the duplicates.
 *
 * Each company runs in its own transaction. Running it again changes nothing that is done.
 */
#[AsCommand(
    name: 'app:products:group',
    description: 'Record the line texts of existing products and merge the products that differ only by the billed period',
)]
final class GroupProductsCommand extends Command implements SignalableCommandInterface
{
    /** Above this many products under one key and unit, the pairwise comparison is skipped. */
    private const BUCKET_LIMIT = 500;
    private const INSERT_BATCH = 200;

    private bool $stop = false;

    public function __construct(
        private readonly Connection $conn,
        private readonly ProductNameNormalizer $names,
        private readonly ProductAliasService $aliases,
        private readonly ProductAutoCoder $autoCoder,
        private readonly ProductMergeRules $rules,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the groups and change nothing')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Only this company (uuid)');
    }

    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Finish the company in hand, then stop.
        $this->stop = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $only = $input->getOption('company');
        if ($only !== null && !Uuid::isValid($only)) {
            $output->writeln('<error>--company must be a uuid.</error>');

            return Command::INVALID;
        }

        $companies = $this->conn->fetchAllAssociative(
            'SELECT p.company_id, c.name, COUNT(*) AS products FROM product p JOIN company c ON c.id = p.company_id
             WHERE p.deleted_at IS NULL' . ($only ? ' AND p.company_id = :c' : '') . '
             GROUP BY p.company_id, c.name ORDER BY p.company_id',
            $only ? ['c' => $only] : [],
        );
        $total = array_sum(array_map(static fn (array $c): int => (int) $c['products'], $companies));

        $progress = new CommandProgress($output, 'products:group', $total);
        $progress->start(sprintf(
            '%s line texts as aliases and merge products that differ only by period: %d companies, %d products%s',
            $dryRun ? 'Dry run, nothing is written. Would record' : 'Record',
            count($companies),
            $total,
            $only ? ', company ' . $only : '',
        ));
        foreach (['grouped', 'merged', 'skipped', 'coded', 'codes', 'aliases'] as $counter) {
            $progress->count($counter, 0);
        }

        $failed = 0;
        foreach ($companies as $company) {
            if ($this->stop) {
                $progress->finish();
                $output->writeln('<comment>Stopped.</comment> Each company is committed on its own and finished work is skipped, so run the same command again to continue.');

                return Command::FAILURE;
            }
            try {
                if (!$dryRun) {
                    $this->conn->beginTransaction();
                }
                $this->groupCompany($company['company_id'], (string) $company['name'], $dryRun, $output, $progress);
                if (!$dryRun) {
                    $this->conn->commit();
                }
            } catch (\Throwable $e) {
                if (!$dryRun && $this->conn->isTransactionActive()) {
                    $this->conn->rollBack();
                }
                ++$failed;
                $output->writeln(sprintf('<error>Company %s: %s</error>', $company['company_id'], $e->getMessage()));
            }
            $progress->advance((int) $company['products']);
        }
        $progress->finish();

        $c = $progress->counters();
        $output->writeln(sprintf(
            '%s%d groups, %d products merged, %d left apart, %d products with a code in a group, %d automatic codes, %d aliases %s, %d companies failed.',
            $dryRun ? 'Dry run: ' : '',
            $c['grouped'] ?? 0,
            $c['merged'] ?? 0,
            $c['skipped'] ?? 0,
            $c['coded'] ?? 0,
            $c['codes'] ?? 0,
            $c['aliases'] ?? 0,
            $dryRun ? 'to record' : 'recorded',
            $failed,
        ));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function groupCompany(string $companyId, string $companyName, bool $dryRun, OutputInterface $output, CommandProgress $progress): void
    {
        $products = $this->rules->fetchProducts($companyId);
        $period = "CASE WHEN JSON_VALID(il.ubl_extensions) THEN JSON_UNQUOTE(JSON_EXTRACT(il.ubl_extensions, '$.invoicePeriod.%s')) END";
        $texts = $this->conn->fetchAllAssociative(
            'SELECT il.product_id, LEFT(TRIM(il.description), 255) COLLATE utf8mb4_bin AS name, il.unit_of_measure AS unit,
                    COALESCE(MIN(i.issue_date), CURDATE()) AS first_date, COALESCE(MAX(i.issue_date), CURDATE()) AS last_date, COUNT(*) AS line_count,
                    MAX(' . sprintf($period, 'startDate') . ') AS period_start, MAX(' . sprintf($period, 'endDate') . ') AS period_end
             FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id JOIN product p ON p.id = il.product_id
             WHERE p.company_id = :c AND p.deleted_at IS NULL AND TRIM(il.description) <> \'\'
             GROUP BY il.product_id, LEFT(TRIM(il.description), 255) COLLATE utf8mb4_bin, il.unit_of_measure
             ORDER BY last_date DESC',
            ['c' => $companyId],
        );

        // Texts and their periods per product; only texts in the product's own unit take part in grouping.
        $names = [];
        $hints = [];
        $lastDate = [];
        $lineCount = [];
        foreach ($texts as $t) {
            $p = $products[$t['product_id']] ?? null;
            if ($p === null) {
                continue;
            }
            if (mb_strtolower((string) $t['unit']) === mb_strtolower((string) $p['unit_of_measure'])) {
                $names[$t['product_id']][$t['name']] = true;
                $hints[$t['product_id'] . "\0" . $t['name']] = LineHints::fromStrings($t['period_start'], $t['period_end']);
                $lastDate[$t['name']] = max($lastDate[$t['name']] ?? '', (string) $t['last_date']);
                $lineCount[$t['name']] = ($lineCount[$t['name']] ?? 0) + (int) $t['line_count'];
            }
        }

        if (!$dryRun) {
            $this->recordAliases($companyId, $products, $texts, $progress);
        } else {
            $existing = array_flip(array_map(
                static fn (array $r): string => $r['name'] . "\0" . mb_strtolower((string) $r['unit_of_measure']),
                $this->conn->fetchAllAssociative('SELECT name, unit_of_measure FROM product_alias WHERE company_id = :c', ['c' => $companyId]),
            ));
            $new = [];
            foreach ($texts as $t) {
                $k = $t['name'] . "\0" . mb_strtolower((string) $t['unit']);
                if (!isset($existing[$k]) && !($products[$t['product_id']]['pinned'] ?? true)) {
                    $new[$k] = true;
                }
            }
            $progress->count('aliases', count($new));
        }

        // Line texts per product before the names join them: what decides an automatic code.
        $variants = [];
        foreach ($products as $id => $p) {
            $variants[$id] = $names[$id] ?? [];
        }

        $buckets = [];
        foreach ($products as $id => $p) {
            if ($p['pinned']) {
                continue;
            }
            $names[$id][(string) $p['name']] = true;
            foreach (array_keys($names[$id]) as $text) {
                $buckets[mb_strtolower((string) $p['unit_of_measure']) . "\0" . $this->names->matchKey((string) $text)][$id] = true;
            }
        }

        $verdicts = [];
        $pair = function (string $a, string $b) use (&$verdicts, $names, $hints): string {
            $k = $a < $b ? "$a|$b" : "$b|$a";
            if (isset($verdicts[$k])) {
                return $verdicts[$k];
            }
            $strong = false;
            $any = false;
            foreach (array_keys($names[$a]) as $x) {
                foreach (array_keys($names[$b]) as $y) {
                    if ($this->names->matchKey((string) $x) !== $this->names->matchKey((string) $y)) {
                        continue;
                    }
                    $any = true;
                    $v = $this->names->compare((string) $x, (string) $y, $hints[$a . "\0" . $x] ?? null, $hints[$b . "\0" . $y] ?? null);
                    if ($v === ProductNameNormalizer::APART) {
                        return $verdicts[$k] = ProductNameNormalizer::APART;
                    }
                    $strong = $strong || $v !== ProductNameNormalizer::WEAK;
                }
            }

            return $verdicts[$k] = !$any ? 'none' : ($strong ? ProductNameNormalizer::STRONG : ProductNameNormalizer::WEAK);
        };

        // Clusters: two clusters join on a sure pair, and only when no member of one is apart from a member of the other.
        $cluster = [];
        foreach (array_keys($products) as $id) {
            $cluster[$id] = [$id];
        }
        $of = array_combine(array_keys($products), array_keys($products));
        $join = function (string $a, string $b) use (&$cluster, &$of): void {
            foreach ($cluster[$b] as $y) {
                $of[$y] = $a;
            }
            $cluster[$a] = [...$cluster[$a], ...$cluster[$b]];
            unset($cluster[$b]);
        };

        // The same code and unit is the same product, whatever the names say.
        $byCode = [];
        foreach ($products as $id => $p) {
            if (!$p['pinned'] && ($code = $this->code($p)) !== null) {
                $byCode[mb_strtolower((string) $p['unit_of_measure']) . "\0" . $code][] = (string) $id;
            }
        }
        foreach ($byCode as $ids) {
            foreach (array_slice($ids, 1) as $id) {
                if ($of[$ids[0]] !== $of[$id]) {
                    $join($of[$ids[0]], $of[$id]);
                }
            }
        }

        /** @var array<string, array{0: string, 1: string}> $codeConflicts pairs the names alone would have merged */
        $codeConflicts = [];
        foreach ($buckets as $members) {
            $ids = array_keys($members);
            if (count($ids) < 2) {
                continue;
            }
            if (count($ids) > self::BUCKET_LIMIT) {
                $output->writeln(sprintf('  <comment>%d products under one key in company %s, compared no further.</comment>', count($ids), $companyId));
                continue;
            }
            for ($i = 0; $i < count($ids); ++$i) {
                for ($j = $i + 1; $j < count($ids); ++$j) {
                    $a = $of[$ids[$i]];
                    $b = $of[$ids[$j]];
                    if ($a === $b || $pair($ids[$i], $ids[$j]) !== ProductNameNormalizer::STRONG) {
                        continue;
                    }
                    foreach ($cluster[$a] as $x) {
                        foreach ($cluster[$b] as $y) {
                            $cx = $this->code($products[$x]);
                            $cy = $this->code($products[$y]);
                            if ($cx !== null && $cy !== null && $cx !== $cy) {
                                $codeConflicts[$x < $y ? "$x|$y" : "$y|$x"] = [$x, $y];
                                continue 3;
                            }
                            if ($pair($x, $y) === ProductNameNormalizer::APART) {
                                continue 3;
                            }
                        }
                    }
                    $join($a, $b);
                }
            }
        }

        $printedCompany = false;
        $header = function () use (&$printedCompany, $output, $companyId, $companyName): void {
            if (!$printedCompany) {
                $output->writeln(sprintf('Company %s %s', $companyId, $companyName));
                $printedCompany = true;
            }
        };
        $coded = [];
        foreach ($codeConflicts as [$x, $y]) {
            $coded[$x] = $coded[$y] = true;
            $header();
            $output->writeln(sprintf(
                '  [%s] kept apart: different codes "%s" (code %s) / "%s" (code %s)',
                $products[$x]['unit_of_measure'], $products[$x]['name'], $products[$x]['code'], $products[$y]['name'], $products[$y]['code'],
            ));
            $progress->count('skipped');
        }
        foreach ($cluster as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            $ids = ProductMergeRules::survivorFirst($ids, $products);
            foreach ($ids as $id) {
                if ($this->code($products[$id]) !== null) {
                    $coded[$id] = true;
                }
            }
            $survivor = $products[$ids[0]];
            $merge = [];
            $skip = [];
            foreach (array_slice($ids, 1) as $id) {
                $reason = ProductMergeRules::keepReason($survivor, $products[$id]);
                if ($reason === null) {
                    $merge[] = $id;
                } else {
                    $skip[$id] = $reason;
                }
            }

            $progress->count('grouped');
            $progress->count('merged', count($merge));
            $progress->count('skipped', count($skip));

            // The text the new name is cut from: the survivor's own name when it is one of the texts,
            // then the text on the most lines, then one written with diacritics, then the newest.
            $groupNames = [];
            foreach ([$ids[0], ...$merge] as $id) {
                foreach (array_keys($names[$id]) as $text) {
                    $text = (string) $text;
                    $groupNames[$text] = [$text === $survivor['name'], $lineCount[$text] ?? 0, $this->hasDiacritics($text), $lastDate[$text] ?? ''];
                }
            }
            uasort($groupNames, static fn (array $a, array $b): int => $b <=> $a);
            // The survivor keeps its name unless a matcher gave it (old automatic products whose name is one of their line texts).
            $autoNamed = ProductMergeRules::autoNamed($survivor, $names[$ids[0]]);
            $newName = $autoNamed && $merge !== [] ? $this->names->displayName(array_map('strval', array_keys($groupNames))) : null;
            // Texts that differ only by case, spacing or diacritics leave the name as it is.
            if ($newName !== null && $this->names->sameText($newName, (string) $survivor['name'])) {
                $newName = null;
            }

            $header();
            $output->writeln(sprintf(
                '  [%s] keep "%s"%s (%d lines)',
                $survivor['unit_of_measure'], $survivor['name'], $this->code($survivor) !== null ? ' code ' . $survivor['code'] : '', $survivor['line_count'],
            ));
            foreach ($merge as $id) {
                $output->writeln(sprintf('      merge "%s" (%d lines)', $products[$id]['name'], $products[$id]['line_count']));
            }
            foreach ($skip as $id => $reason) {
                $output->writeln(sprintf('      leave "%s" (%s)', $products[$id]['name'], $reason));
            }
            if ($newName !== null && $newName !== $survivor['name']) {
                $output->writeln(sprintf('      name becomes "%s"', $newName));
            }

            foreach ($merge as $id) {
                $variants[$ids[0]] += $variants[$id];
                $products[$ids[0]]['has_outgoing'] = $products[$ids[0]]['has_outgoing'] || $products[$id]['has_outgoing'];
                $products[$id]['merged'] = true;
            }

            if ($dryRun || $merge === []) {
                continue;
            }
            $this->aliases->merge($companyId, $ids[0], $merge, ProductAlias::ORIGIN_RULE);
            if ($newName !== null && $newName !== '' && $newName !== $survivor['name']) {
                $this->conn->executeStatement('UPDATE product SET name = :n, auto_named = 1, updated_at = NOW() WHERE id = :id', ['n' => $newName, 'id' => $ids[0]]);
            }
        }
        $progress->count('coded', count($coded));

        // A product that groups two or more texts, has no code, was never coded before and was
        // never on an outgoing document gets the next automatic code.
        $next = $dryRun ? $this->autoCoder->peekNext($companyId) : null;
        foreach ($products as $id => $p) {
            if ($p['pinned'] || !empty($p['merged']) || count($variants[$id]) < 2 || $this->code($p) !== null || $p['auto_coded_at'] !== null || $p['has_outgoing']) {
                continue;
            }
            if ($dryRun) {
                $code = ProductAutoCoder::format($next++);
            } else {
                $code = $this->autoCoder->claimNext($companyId);
                $this->conn->executeStatement(
                    "UPDATE product SET code = :code, auto_coded_at = NOW(), updated_at = NOW() WHERE id = :id AND (code IS NULL OR code = '') AND auto_coded_at IS NULL",
                    ['code' => $code, 'id' => $id],
                );
            }
            $header();
            $output->writeln(sprintf('  [%s] code %s for "%s" (%d texts, received only)', $p['unit_of_measure'], $code, $p['name'], count($variants[$id])));
            $progress->count('codes');
        }
    }

    private function hasDiacritics(string $text): bool
    {
        return (bool) preg_match('/[ăâîșşțţĂÂÎȘŞȚŢ]/u', $text);
    }

    /**
     * Writes an alias for every distinct text, the match key of every product without one, and
     * marks as named by a matcher the automatic products still named after one of their lines.
     */
    private function recordAliases(string $companyId, array $products, array $texts, CommandProgress $progress): void
    {
        $rows = [];
        $flush = function () use (&$rows, $progress): void {
            if ($rows === []) {
                return;
            }
            $sql = 'INSERT IGNORE INTO product_alias (id, product_id, company_id, name, unit_of_measure, match_key, first_seen_at, last_seen_at, origin, locked) VALUES '
                . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'));
            $progress->count('aliases', $this->conn->executeStatement($sql, array_merge(...$rows)));
            $rows = [];
        };
        $byProduct = [];
        foreach ($texts as $t) {
            $p = $products[$t['product_id']] ?? null;
            if ($p === null || $p['pinned']) {
                continue;
            }
            $byProduct[$t['product_id']][$t['name']] = true;
            $rows[] = [
                Uuid::v7()->toRfc4122(), $t['product_id'], $companyId, $t['name'], mb_substr((string) $t['unit'], 0, 20),
                $this->names->matchKey((string) $t['name']), $t['first_date'] . ' 00:00:00', $t['last_date'] . ' 00:00:00', ProductAlias::ORIGIN_RULE,
            ];
            if (count($rows) >= self::INSERT_BATCH) {
                $flush();
            }
        }
        $flush();

        foreach ($products as $id => $p) {
            if ($p['pinned'] || $p['match_key'] !== null) {
                continue;
            }
            $this->conn->executeStatement(
                'UPDATE product SET match_key = :k, auto_named = :a WHERE id = :id AND match_key IS NULL',
                ['k' => $this->names->matchKey((string) $p['name']), 'a' => ProductMergeRules::createdFromLine($p, $byProduct[$id] ?? []) ? 1 : (int) $p['auto_named'], 'id' => $id],
            );
        }
    }

    /** The product code, lower case, or null when it has none. */
    private function code(array $p): ?string
    {
        return ProductMergeRules::code($p);
    }
}
