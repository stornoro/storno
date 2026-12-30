<?php

namespace App\Command\Receipt;

use App\Command\Support\CommandProgress;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Receipts are called "Bon" since 2.7.107. The defaults in code changed, but a
 * company that saved its receipt email template kept "Bon fiscal" in the subject
 * or the body. This command drops the word "fiscal" after "bon", "bonul" and
 * "bonului" in the subject and body of receipt email templates.
 *
 * Other stored texts with the phrase are counted and listed, never changed:
 * email templates of other categories (an invoice template may mention a
 * receipt on purpose) and PDF label overrides (a title the user typed).
 */
#[AsCommand(
    name: 'app:receipts:rename-bon-fiscal',
    description: 'Replace "Bon fiscal" with "Bon" in saved receipt email templates (dry run unless --apply)',
)]
class RenameBonFiscalCommand extends Command
{
    /** "bon", "bonul" or "bonului" followed by "fiscal"; the first word keeps its case. */
    public const PATTERN = '/\b(bon(?:ul|ului)?)[ \x{00A0}]+fiscal\b/iu';

    private const BATCH_SIZE = 500;
    private const EXAMPLE_IDS = 10;

    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    /**
     * Applies the rename to one text.
     *
     * @param array<string, int> $phrases matched phrases with their counts, filled in
     */
    public static function rename(string $text, array &$phrases = []): string
    {
        return (string) preg_replace_callback(self::PATTERN, static function (array $m) use (&$phrases): string {
            $phrases[$m[0]] = ($phrases[$m[0]] ?? 0) + 1;

            return $m[1];
        }, $text);
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count and list the matches without writing (the default)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the replacements to receipt email templates')
            ->setHelp(<<<'HELP'
Replaces "Bon fiscal" with "Bon" in the subject and body of saved receipt email
templates. Matches "bon", "bonul" and "bonului" followed by "fiscal", in any case;
the first word keeps its case ("BON FISCAL" becomes "BON").

Without --apply the command only reports: matched rows per table and column, up
to 10 example ids and the matched phrases. Email templates of other categories
and PDF label overrides are reported and never changed.

Back up the email_template table before running with --apply.
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');

        if ($apply && $input->getOption('dry-run')) {
            $io->error('Use --dry-run or --apply, not both.');

            return Command::INVALID;
        }

        $io->title($apply ? 'Rename "Bon fiscal" in receipt email templates (apply)' : 'Rename "Bon fiscal" in receipt email templates (dry run)');

        $receipt = $this->scanEmailTemplates($output, true, $apply);
        $others = $this->scanEmailTemplates($output, false, false);
        $labels = $this->scanLabelOverrides($output);

        $rows = [];
        foreach ([...$receipt, ...$others, ...$labels] as $result) {
            $rows[] = [
                $result['scope'],
                $result['action'],
                $result['rows'],
                $result['occurrences'],
                implode(', ', array_map(static fn (string $p, int $n): string => sprintf('"%s" x%d', $p, $n), array_keys($result['phrases']), $result['phrases'])) ?: '-',
                implode(', ', $result['ids']) ?: '-',
            ];
        }
        $io->table(['Table.column', 'Action', 'Rows', 'Matches', 'Phrases', sprintf('Example ids (up to %d)', self::EXAMPLE_IDS)], $rows);

        $changed = array_sum(array_column($receipt, 'rows'));
        if ($apply) {
            $io->success(sprintf('%d receipt email template field(s) updated.', $changed));
        } else {
            $io->note(sprintf('Dry run: nothing written. %d receipt email template field(s) would change. Back up email_template, then run again with --apply.', $changed));
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<array{scope: string, action: string, rows: int, occurrences: int, phrases: array<string, int>, ids: list<string>}>
     */
    private function scanEmailTemplates(OutputInterface $output, bool $receipt, bool $apply): array
    {
        $where = sprintf(
            "category %s 'receipt' AND (LOWER(subject) LIKE '%%fiscal%%' OR LOWER(body) LIKE '%%fiscal%%')",
            $receipt ? '=' : '<>',
        );
        $total = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM email_template WHERE $where");

        $label = $receipt ? 'receipt templates' : 'other templates';
        $progress = new CommandProgress($output, 'rename-bon-fiscal', $total);
        $progress->start(sprintf(
            'Scanning %d %s that mention "fiscal" (%s), batches of %d.',
            $total,
            $label,
            $apply ? 'writing changes' : 'read only',
            self::BATCH_SIZE,
        ));

        $results = [];
        foreach (['subject', 'body'] as $column) {
            $action = $receipt ? ($apply ? 'updated' : 'would update') : 'report only';
            $results[$column] = ['scope' => "email_template.$column (" . ($receipt ? 'receipt' : 'other categories') . ')', 'action' => $action, 'rows' => 0, 'occurrences' => 0, 'phrases' => [], 'ids' => []];
        }

        $lastId = '';
        while (true) {
            $batch = $this->connection->fetchAllAssociative(
                "SELECT id, subject, body FROM email_template WHERE $where AND id > ? ORDER BY id LIMIT " . self::BATCH_SIZE,
                [$lastId],
            );
            if ($batch === []) {
                break;
            }

            $updates = [];
            foreach ($batch as $row) {
                $lastId = (string) $row['id'];
                $changes = [];
                foreach (['subject', 'body'] as $column) {
                    $phrases = [];
                    $renamed = self::rename((string) $row[$column], $phrases);
                    if ($phrases === []) {
                        continue;
                    }
                    $this->record($results[$column], $lastId, $phrases);
                    $changes[$column] = $renamed;
                }
                if ($changes !== []) {
                    $progress->count($receipt ? 'matched' : 'reported');
                    $updates[$lastId] = $changes;
                }
                $progress->advance();
            }

            if ($apply && $updates !== []) {
                $this->connection->transactional(function (Connection $connection) use ($updates): void {
                    $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
                    foreach ($updates as $id => $changes) {
                        $connection->update('email_template', $changes + ['updated_at' => $now], ['id' => $id]);
                    }
                });
                $progress->count('updated', count($updates));
            }
        }
        $progress->finish();

        return array_values($results);
    }

    /**
     * @return list<array{scope: string, action: string, rows: int, occurrences: int, phrases: array<string, int>, ids: list<string>}>
     */
    private function scanLabelOverrides(OutputInterface $output): array
    {
        $where = "label_overrides IS NOT NULL AND LOWER(label_overrides) LIKE '%fiscal%'";
        $total = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pdf_template_config WHERE $where");

        $progress = new CommandProgress($output, 'rename-bon-fiscal', $total);
        $progress->start(sprintf('Scanning %d PDF label override sets that mention "fiscal" (read only).', $total));

        $result = ['scope' => 'pdf_template_config.label_overrides', 'action' => 'report only', 'rows' => 0, 'occurrences' => 0, 'phrases' => [], 'ids' => []];
        $lastId = '';
        while (true) {
            $batch = $this->connection->fetchAllAssociative(
                "SELECT id, label_overrides FROM pdf_template_config WHERE $where AND id > ? ORDER BY id LIMIT " . self::BATCH_SIZE,
                [$lastId],
            );
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $lastId = (string) $row['id'];
                $overrides = json_decode((string) $row['label_overrides'], true);
                $phrases = [];
                foreach (is_array($overrides) ? $overrides : [] as $entry) {
                    if (is_array($entry) && is_string($entry['text'] ?? null)) {
                        self::rename($entry['text'], $phrases);
                    }
                }
                if ($phrases !== []) {
                    $this->record($result, $lastId, $phrases);
                    $progress->count('reported');
                }
                $progress->advance();
            }
        }
        $progress->finish();

        return [$result];
    }

    /**
     * @param array{rows: int, occurrences: int, phrases: array<string, int>, ids: list<string>} $result
     * @param array<string, int> $phrases
     */
    private function record(array &$result, string $id, array $phrases): void
    {
        ++$result['rows'];
        foreach ($phrases as $phrase => $count) {
            $result['occurrences'] += $count;
            $result['phrases'][$phrase] = ($result['phrases'][$phrase] ?? 0) + $count;
        }
        if (count($result['ids']) < self::EXAMPLE_IDS) {
            $result['ids'][] = $id;
        }
    }
}
