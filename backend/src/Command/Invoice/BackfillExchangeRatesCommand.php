<?php

declare(strict_types=1);

namespace App\Command\Invoice;

use App\Command\Support\CommandProgress;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Service\Anaf\ArchivedInvoiceXml;
use App\Service\Anaf\EFacturaXmlParser;
use App\Service\Cache\CompanyStatsCache;
use App\Service\ExchangeRateService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Stores the exchange rate on foreign currency invoices that have none, the way issuing does since
 * ExchangeRateService::getInvoiceRate(): the original's rate for a storno, else the last BNR rate
 * before the tax date. A received invoice takes the rate its archived XML implies, when the XML
 * gives the VAT in lei.
 *
 * Originals go first and invoices with a parent second, so a storno finds its original's rate.
 * The writes are plain SQL: no events, webhooks or realtime messages, and updated_at stays. Every
 * changed id goes to a CSV in var/exchange-rate-backfill, which --revert takes back.
 */
#[AsCommand(
    name: 'app:invoice:backfill-exchange-rates',
    description: 'Fill the missing exchange rate of foreign currency invoices (dry run without --apply)',
)]
class BackfillExchangeRatesCommand extends Command implements SignalableCommandInterface
{
    private const BATCH = 500;
    private const STAGES = ['originals', 'children'];
    private const CSV_HEADER = ['invoice_id', 'company_id', 'currency', 'old_rate', 'new_rate'];

    /** Also repeated in the UPDATE, so a rate written by someone else in the meantime is never replaced. */
    private const CANDIDATE = "i.currency <> 'RON' AND i.currency <> '' AND (i.exchange_rate IS NULL OR i.exchange_rate = 0)
        AND i.status NOT IN ('draft', 'cancelled') AND i.deleted_at IS NULL";

    private bool $stop = false;

    /** @var array<string, string> rates found in this run, by invoice id: a dry run has no stored ones to read */
    private array $found = [];

    /** @var array<string, array{min: float, max: float, filled: int, unavailable: int}> */
    private array $byCurrency = [];

    /** @var array<string, array<string, array{filled: int, unavailable: int}>> */
    private array $byCompany = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $conn,
        private readonly ExchangeRateService $exchangeRates,
        private readonly EFacturaXmlParser $xmlParser,
        private readonly ArchivedInvoiceXml $archive,
        private readonly CompanyStatsCache $statsCache,
        #[Autowire('%kernel.project_dir%/var/exchange-rate-backfill')]
        private readonly string $csvDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write. Without it nothing is changed')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Only this company (uuid)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many invoices', '0')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Continue after this point, <stage>:<invoice id> (printed when a run is interrupted)')
            ->addOption('revert', null, InputOption::VALUE_REQUIRED, 'Undo the changes listed in this CSV (with --apply; without it only counts them)');
    }

    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Finish the batch in hand, then stop; the loops check the flag.
        $this->stop = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $apply = (bool) $input->getOption('apply');
        if ($input->getOption('revert') !== null) {
            return $this->revert((string) $input->getOption('revert'), $apply, $output, $err);
        }

        $company = $input->getOption('company');
        $limit = max(0, (int) $input->getOption('limit'));
        [$afterStage, $afterId] = explode(':', (string) ($input->getOption('after') ?? ''), 2) + ['', ''];
        if (($company !== null && !Uuid::isValid($company))
            || ($input->getOption('after') !== null && (!in_array($afterStage, self::STAGES, true) || !Uuid::isValid($afterId)))
        ) {
            $err->writeln('<error>--company is a uuid, --after is originals:<invoice id> or children:<invoice id>.</error>');

            return Command::INVALID;
        }
        $this->found = $this->byCurrency = $this->byCompany = [];

        $stages = [];
        $left = $limit;
        foreach (self::STAGES as $stage) {
            if ($afterStage === 'children' && $stage === 'originals') {
                continue;
            }
            $ids = $limit > 0 && $left === 0 ? [] : $this->candidates($stage, $company, $stage === $afterStage ? $afterId : '', $left);
            $left -= $limit > 0 ? count($ids) : 0;
            $stages[$stage] = $ids;
        }
        $total = array_sum(array_map(count(...), $stages));

        $csvPath = null;
        $csv = null;
        if ($apply && $total > 0) {
            [$csvPath, $csv] = $this->openCsv();
        }

        $progress = new CommandProgress($output, 'invoice:backfill-rates', $total);
        $progress->start(sprintf(
            '%s: %d invoices without a rate (%s)%s%s%s',
            $apply ? 'APPLY' : 'dry run, nothing is written',
            $total,
            implode(', ', array_map(static fn (string $stage, array $ids): string => count($ids) . ' ' . ($stage === 'originals' ? 'originals' : 'with a parent document'), array_keys($stages), $stages)),
            $company !== null ? ' in company ' . $company : '',
            $afterId !== '' ? ', after ' . $afterStage . ':' . $afterId : '',
            $csvPath !== null ? ', changed ids in ' . $csvPath : '',
        ));

        $resume = null;
        foreach ($stages as $stage => $ids) {
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                if ($this->stop) {
                    break 2;
                }
                $this->fill($chunk, $apply, $csv, $progress);
                $progress->advance(count($chunk));
                $resume = $stage . ':' . end($chunk);
            }
        }
        $progress->finish();
        if ($csv !== null) {
            fclose($csv);
        }

        $this->report($output, $apply);
        $counters = $progress->counters();
        $err->writeln(sprintf(
            '%s %d, no rate available for %d, skipped %d (changed by someone else meanwhile).',
            $apply ? 'Filled' : 'Would fill',
            $counters['filled'] ?? 0,
            $counters['unavailable'] ?? 0,
            $counters['skipped'] ?? 0,
        ));
        if ($csvPath !== null) {
            $err->writeln(sprintf('To undo: --revert=%s --apply', $csvPath));
        }
        if ($this->stop && $resume !== null) {
            $err->writeln(sprintf('Interrupted. Resume with the same options and --after=%s', $resume));
        }

        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function candidates(string $stage, ?string $company, string $after, int $limit): array
    {
        $sql = 'SELECT i.id FROM invoice i WHERE ' . self::CANDIDATE . ' AND i.id > :after AND i.parent_document_id IS ' . ($stage === 'originals' ? 'NULL' : 'NOT NULL');
        $params = ['after' => $after];
        if ($company !== null) {
            $sql .= ' AND i.company_id = :company';
            $params['company'] = $company;
        }

        return $this->conn->fetchFirstColumn($sql . ' ORDER BY i.id' . ($limit > 0 ? ' LIMIT ' . $limit : ''), $params);
    }

    /**
     * @param list<string>  $ids
     * @param resource|null $csv
     */
    private function fill(array $ids, bool $apply, $csv, CommandProgress $progress): void
    {
        $rows = $this->conn->fetchAllAssociativeIndexed(
            'SELECT i.id, i.company_id, UPPER(i.currency) AS currency, i.direction, i.issue_date, i.tax_point_date, i.vat_total, i.xml_path, i.exchange_rate,
                    p.id AS parent_id, p.currency AS parent_currency, p.issue_date AS parent_issue_date, p.tax_point_date AS parent_tax_point_date, p.exchange_rate AS parent_rate
             FROM invoice i LEFT JOIN invoice p ON p.id = i.parent_document_id
             WHERE i.id IN (:ids) ORDER BY i.id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        $rates = [];
        $unavailable = 0;
        foreach ($rows as $id => $row) {
            $rate = $this->rate($row);
            if ($rate === null || (float) $rate <= 0.0) {
                $this->tally($row, null);
                $progress->count('unavailable');
                ++$unavailable;
                continue;
            }
            $rates[$id] = $this->found[$id] = $rate;
        }

        if ($apply && $rates !== []) {
            $rates = $this->conn->transactional(fn (): array => $this->write($rows, $rates, $csv));
            foreach (array_unique(array_map(static fn (string $id): string => $rows[$id]['company_id'], array_keys($rates))) as $companyId) {
                $this->statsCache->invalidate($companyId);
            }
        }
        foreach ($rates as $id => $rate) {
            $this->tally($rows[$id], (float) $rate);
            $progress->count('filled');
        }
        $skipped = count($ids) - count($rates) - $unavailable;
        if ($skipped > 0) {
            $progress->count('skipped', $skipped);
        }
    }

    /**
     * Locks the rows that still have no rate, lists them in the CSV, then updates them. The list
     * comes before the commit: a crash in between leaves lines in the CSV that were never written,
     * and the revert ignores those.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param array<string, string>               $rates
     * @param resource                            $csv
     *
     * @return array<string, string> the rates written
     */
    private function write(array $rows, array $rates, $csv): array
    {
        $open = $this->conn->fetchFirstColumn(
            'SELECT i.id FROM invoice i WHERE i.id IN (:ids) AND ' . self::CANDIDATE . ' FOR UPDATE',
            ['ids' => array_keys($rates)],
            ['ids' => ArrayParameterType::STRING],
        );
        $rates = array_intersect_key($rates, array_flip($open));

        $byRate = [];
        foreach ($rates as $id => $rate) {
            $row = $rows[$id];
            if (fputcsv($csv, [$id, $row['company_id'], $row['currency'], (string) $row['exchange_rate'], $rate], ',', '"', '') === false) {
                throw new \RuntimeException('The list of changed invoices cannot be written; nothing was changed in this batch.');
            }
            $byRate[$rate][] = $id;
        }
        if (!fflush($csv)) {
            throw new \RuntimeException('The list of changed invoices cannot be written; nothing was changed in this batch.');
        }
        foreach ($byRate as $rate => $ids) {
            $this->conn->executeStatement(
                'UPDATE invoice i SET i.exchange_rate = :rate WHERE i.id IN (:ids) AND ' . self::CANDIDATE,
                ['rate' => $rate, 'ids' => $ids],
                ['ids' => ArrayParameterType::STRING],
            );
        }

        return $rates;
    }

    /** @param array<string, mixed> $row */
    private function rate(array $row): ?string
    {
        // Unsaved copies, so the rule stays in ExchangeRateService
        $invoice = self::copy($row['currency'], $row['issue_date'], $row['tax_point_date'], null);
        if ($row['parent_id'] !== null) {
            $invoice->setParentDocument(self::copy(
                (string) $row['parent_currency'],
                $row['parent_issue_date'],
                $row['parent_tax_point_date'],
                (float) $row['parent_rate'] > 0.0 ? $row['parent_rate'] : ($this->found[$row['parent_id']] ?? null),
            ));
        }

        if ($row['direction'] === 'incoming' && (float) $row['vat_total'] !== 0.0 && $row['xml_path'] !== null) {
            $fromXml = $this->rateFromXml($row, $invoice);
            if ($fromXml !== null) {
                return $fromXml;
            }
        }

        return $this->exchangeRates->getInvoiceRate($invoice);
    }

    /** @param array<string, mixed> $row */
    private function rateFromXml(array $row, Invoice $invoice): ?string
    {
        $xml = $this->archive->read($row['xml_path'], $this->em->find(Company::class, Uuid::fromString($row['company_id'])));
        if ($xml === null) {
            return null;
        }
        try {
            $parsed = $this->xmlParser->parse($xml);
        } catch (\Throwable) {
            return null;
        }
        if ($parsed->vatTotalInLei === null || strtoupper($parsed->currency) !== $row['currency']) {
            return null;
        }

        return $this->exchangeRates->getDocumentRate($row['currency'], ExchangeRateService::taxDate($invoice), $parsed->vatTotal, $parsed->vatTotalInLei);
    }

    private static function copy(string $currency, string $issueDate, ?string $taxPointDate, ?string $rate): Invoice
    {
        return (new Invoice())
            ->setCurrency($currency)
            ->setIssueDate(new \DateTime($issueDate))
            ->setTaxPointDate($taxPointDate !== null ? new \DateTime($taxPointDate) : null)
            ->setExchangeRate($rate);
    }

    /** @param array<string, mixed> $row */
    private function tally(array $row, ?float $rate): void
    {
        $key = $rate !== null ? 'filled' : 'unavailable';
        $this->byCompany[$row['company_id']][$row['currency']] ??= ['filled' => 0, 'unavailable' => 0];
        ++$this->byCompany[$row['company_id']][$row['currency']][$key];
        $total = &$this->byCurrency[$row['currency']];
        $total ??= ['min' => \INF, 'max' => 0.0, 'filled' => 0, 'unavailable' => 0];
        ++$total[$key];
        if ($rate !== null) {
            $total['min'] = min($total['min'], $rate);
            $total['max'] = max($total['max'], $rate);
        }
    }

    private function report(OutputInterface $output, bool $apply): void
    {
        $filled = $apply ? 'filled' : 'would_fill';
        $output->writeln(implode("\t", ['company', 'currency', $filled, 'no_rate']));
        ksort($this->byCompany);
        foreach ($this->byCompany as $companyId => $currencies) {
            ksort($currencies);
            foreach ($currencies as $currency => $n) {
                $output->writeln(implode("\t", [$companyId, $currency, $n['filled'], $n['unavailable']]));
            }
        }
        $output->writeln('');
        $output->writeln(implode("\t", ['currency', $filled, 'no_rate', 'min_rate', 'max_rate']));
        ksort($this->byCurrency);
        foreach ($this->byCurrency as $currency => $n) {
            $range = $n['filled'] > 0 ? [number_format($n['min'], 4, '.', ''), number_format($n['max'], 4, '.', '')] : ['-', '-'];
            $output->writeln(implode("\t", [$currency, $n['filled'], $n['unavailable'], ...$range]));
        }
    }

    /** @return array{string, resource} */
    private function openCsv(): array
    {
        if (!is_dir($this->csvDir) && !@mkdir($this->csvDir, 0o775, true) && !is_dir($this->csvDir)) {
            throw new \RuntimeException('Cannot create ' . $this->csvDir);
        }
        $path = sprintf('%s/%s-%s.csv', $this->csvDir, date('Ymd-His'), bin2hex(random_bytes(2)));
        $csv = fopen($path, 'x');
        if ($csv === false) {
            throw new \RuntimeException('Cannot write ' . $path);
        }
        fputcsv($csv, self::CSV_HEADER, ',', '"', '');

        return [$path, $csv];
    }

    /** Puts the old value back where the invoice still has the rate this command gave it. */
    private function revert(string $path, bool $apply, OutputInterface $output, OutputInterface $err): int
    {
        $csv = is_file($path) ? fopen($path, 'r') : false;
        if ($csv === false || fgetcsv($csv, null, ',', '"', '') !== self::CSV_HEADER) {
            $err->writeln(sprintf('<error>%s is not a list written by this command.</error>', $path));

            return Command::FAILURE;
        }
        $rows = [];
        while (($row = fgetcsv($csv, null, ',', '"', '')) !== false) {
            if (count($row) === 5 && Uuid::isValid($row[0]) && is_numeric($row[4])) {
                $rows[] = $row;
            }
        }
        fclose($csv);

        $progress = new CommandProgress($output, 'invoice:revert-rates', count($rows));
        $progress->start(sprintf('%s: %d invoices listed in %s', $apply ? 'REVERT' : 'dry run, nothing is written', count($rows), $path));
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            if ($this->stop) {
                break;
            }
            $groups = [];
            $companies = [];
            foreach ($chunk as [$id, $companyId, , $old, $new]) {
                $groups[$old . '|' . $new][] = $id;
                $companies[$companyId] = true;
            }
            $reverted = 0;
            $this->conn->transactional(function () use ($groups, $apply, &$reverted): void {
                foreach ($groups as $key => $ids) {
                    [$old, $new] = explode('|', $key);
                    $params = ['ids' => $ids, 'new' => $new];
                    $types = ['ids' => ArrayParameterType::STRING];
                    $where = 'WHERE id IN (:ids) AND exchange_rate = CAST(:new AS DECIMAL(10, 4))';
                    $reverted += $apply
                        ? (int) $this->conn->executeStatement("UPDATE invoice SET exchange_rate = :old $where", $params + ['old' => $old !== '' ? $old : null], $types)
                        : (int) $this->conn->fetchOne("SELECT COUNT(*) FROM invoice $where", $params, $types);
                }
            });
            if ($apply) {
                array_map($this->statsCache->invalidate(...), array_keys($companies));
            }
            $progress->count('reverted', $reverted);
            $progress->count('left-alone', count($chunk) - $reverted);
            $progress->advance(count($chunk));
        }
        $progress->finish();

        $counters = $progress->counters();
        $err->writeln(sprintf(
            '%s %d, left alone %d (the rate changed since, or was never written).',
            $apply ? 'Reverted' : 'Would revert',
            $counters['reverted'] ?? 0,
            $counters['left-alone'] ?? 0,
        ));
        if ($this->stop) {
            $err->writeln('Interrupted. Run the same command again: invoices already reverted are left alone.');
        }

        return Command::SUCCESS;
    }
}
