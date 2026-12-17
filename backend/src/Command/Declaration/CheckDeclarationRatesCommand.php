<?php

declare(strict_types=1);

namespace App\Command\Declaration;

use App\Command\Support\CommandProgress;
use App\Entity\Company;
use App\Service\Declaration\DeclarationDataPopulatorInterface;
use App\Service\Declaration\DeclarationFigures;
use App\Service\Declaration\InvoiceRonConverter;
use App\Service\Declaration\Populator\D300Populator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * Lists the filed D300, D394 and D406 whose period has foreign currency invoices without a stored
 * rate, which the populators used to count 1 to 1, and compares what was filed with two
 * recomputations from today's invoices: one with the dated rates, one still at 1 to 1.
 *
 *   rate effect   recomputed minus recomputed at 1 to 1
 *   other         recomputed at 1 to 1 minus filed: invoices added, edited or cancelled since
 *
 * It only reads. Run it before app:invoice:backfill-exchange-rates, which removes the invoices it
 * looks for.
 */
#[AsCommand(
    name: 'app:declaration:check-rates',
    description: 'Compare filed D300, D394 and D406 with a recomputation, where invoices had no exchange rate (read only)',
)]
class CheckDeclarationRatesCommand extends Command implements SignalableCommandInterface
{
    private const TYPES = ['d300', 'd394', 'd406'];
    private const FILED = ['submitted', 'processing', 'accepted'];
    private const WITHOUT_RATE = "i.currency <> 'RON' AND i.currency <> '' AND (i.exchange_rate IS NULL OR i.exchange_rate = 0)";

    private bool $stop = false;

    /** @param iterable<DeclarationDataPopulatorInterface> $populators */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceRonConverter $ronConverter,
        private readonly FilesystemOperator $defaultStorage,
        #[AutowireIterator('app.declaration_data_populator')]
        private readonly iterable $populators,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Only this company (uuid)')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Only this form: d300, d394 or d406')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text (tab separated, one line per field) or json', 'text')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many affected returns', '0')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Continue after this declaration id (printed when a run is interrupted)');
    }

    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Finish the return in hand, then stop; the loop checks the flag.
        $this->stop = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $company = $input->getOption('company');
        $type = $input->getOption('type') !== null ? strtolower((string) $input->getOption('type')) : null;
        $json = $input->getOption('format') === 'json';
        $limit = max(0, (int) $input->getOption('limit'));
        $after = $input->getOption('after');
        if (!in_array($input->getOption('format'), ['text', 'json'], true)
            || ($type !== null && !in_array($type, self::TYPES, true))
            || ($company !== null && !Uuid::isValid($company))
            || ($after !== null && !Uuid::isValid($after))
        ) {
            $err->writeln('<error>--format is text or json, --type is d300, d394 or d406, --company and --after are uuids.</error>');

            return Command::INVALID;
        }

        $ids = $this->filedReturns($company, $type, $after);
        $progress = new CommandProgress($output, 'declaration:check-rates', count($ids));
        $progress->start(sprintf(
            'read only: %d filed %s in companies with foreign currency invoices without a rate%s%s',
            count($ids),
            $type !== null ? strtoupper($type) : 'D300, D394 and D406',
            $limit > 0 ? ', at most ' . $limit . ' affected' : '',
            $after !== null ? ', after ' . $after : '',
        ));

        if ($json) {
            $output->write('[');
        } else {
            $output->writeln(implode("\t", ['id', 'company', 'type', 'period', 'status', 'origin', 'invoices', 'currencies', 'field', 'filed', 'recomputed', 'recomputed_1to1', 'difference', 'rate_effect', 'other', 'note']));
        }

        $found = 0;
        $last = $after;
        foreach ($ids as $id) {
            if ($this->stop || ($limit > 0 && $found >= $limit)) {
                break;
            }
            $row = $this->examine($id);
            $this->em->clear();
            $last = $id;
            if ($row !== null) {
                $json ? $output->write(($found > 0 ? ',' : '') . "\n" . json_encode($row, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)) : $this->writeText($output, $row);
                ++$found;
                $progress->count($row['result']);
            } else {
                $progress->count('not-affected');
            }
            $progress->advance();
        }
        if ($json) {
            $output->writeln("\n]");
        }
        $progress->finish();

        if ($this->stop && $last !== null) {
            $err->writeln(sprintf('Interrupted. Resume with the same options and --after=%s', $last));
        }
        $counters = $progress->counters();
        $err->writeln(sprintf(
            '%d returns with such invoices: %d made by Storno and changed by the rate, %d made elsewhere, %d not changed by it, %d without filed figures, %d failed. Nothing was written.',
            $found,
            $counters['rate'] ?? 0,
            $counters['other-origin'] ?? 0,
            $counters['no-effect'] ?? 0,
            $counters['no-figures'] ?? 0,
            $counters['failed'] ?? 0,
        ));

        return ($counters['failed'] ?? 0) > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return list<string> */
    private function filedReturns(?string $company, ?string $type, ?string $after): array
    {
        $conn = $this->em->getConnection();
        $companies = $company !== null ? [$company] : $conn->fetchFirstColumn(
            'SELECT DISTINCT i.company_id FROM invoice i WHERE i.deleted_at IS NULL AND ' . self::WITHOUT_RATE,
        );
        if ($companies === []) {
            return [];
        }

        return $conn->fetchFirstColumn(
            'SELECT d.id FROM tax_declaration d
             WHERE d.deleted_at IS NULL AND d.company_id IN (:companies) AND d.type IN (:types) AND d.status IN (:filed) AND d.id > :after
             ORDER BY d.id',
            ['companies' => $companies, 'types' => $type !== null ? [$type] : self::TYPES, 'filed' => self::FILED, 'after' => $after ?? ''],
            ['companies' => ArrayParameterType::STRING, 'types' => ArrayParameterType::STRING, 'filed' => ArrayParameterType::STRING],
        );
    }

    /** @return array<string, mixed>|null null when the period has no invoice without a rate */
    private function examine(string $id): ?array
    {
        // Only the parts of `data` that hold totals: the whole document of a D406 can be very large.
        $d = $this->em->getConnection()->fetchAssociative(
            "SELECT d.company_id, d.type, d.status, d.year, d.month, d.period_type, d.xml_path, d.metadata, d.submitted_at,
                    JSON_EXTRACT(d.data, '$.rows') AS data_rows,
                    IF(d.type = 'd394', JSON_EXTRACT(d.data, '$.partners'), NULL) AS partners,
                    IF(d.type = 'd406', JSON_EXTRACT(d.data, '$.totals'), NULL) AS totals
             FROM tax_declaration d WHERE d.id = :id",
            ['id' => $id],
        );
        if ($d === false) {
            return null;
        }
        $decode = static fn (mixed $value): ?array => is_string($value) && is_array($v = json_decode($value, true)) ? $v : null;
        $data = array_filter(['rows' => $decode($d['data_rows']), 'partners' => $decode($d['partners']), 'totals' => $decode($d['totals'])], is_array(...));

        // An uploaded XML is stored with the form's default period; its own header tells the real one.
        $kind = (string) ($data['rows']['tip_decont'] ?? $data['rows']['tip_D394'] ?? '');
        $periodType = $d['period_type'] === 'quarterly' || $kind === 'T' ? 'quarterly' : 'monthly';
        $year = (int) $d['year'];
        $month = (int) $d['month'];
        [$from, $to] = D300Populator::periodBounds($year, $month, $periodType);

        $currencies = $this->invoicesWithoutRate($d['company_id'], $d['type'], $from, $to);
        if ($currencies === []) {
            return null;
        }

        $metadata = $decode($d['metadata']) ?? [];
        $uploaded = ($metadata['externalXml'] ?? false) === true;
        $origin = match (true) {
            $uploaded => 'uploaded',
            ($metadata['source'] ?? null) === 'anaf_sync' => 'synced',
            ($metadata['filedExternally'] ?? false) === true => 'filed-elsewhere',
            default => 'storno',
        };
        $notes = [];
        if ($uploaded) {
            $notes[] = 'made in another program: the missing rate did not reach it through Storno';
        }
        if ($origin === 'filed-elsewhere') {
            $notes[] = 'filed outside Storno: the filed figures are those of the copy in Storno';
        }
        if (in_array($kind, ['S', 'A'], true)) {
            $notes[] = 'half-year or annual return, compared with one month only';
        }

        $filed = DeclarationFigures::fromData($d['type'], $data);
        $source = 'data';
        if ($filed === null) {
            $xml = $this->storedXml($d['xml_path']);
            $filed = $xml !== null ? DeclarationFigures::fromXml($d['type'], $xml) : null;
            $source = $filed !== null ? 'xml' : null;
        }
        if ($filed === null) {
            $notes[] = 'the filed figures are not in Storno';
        }

        $recomputed = $atOne = null;
        try {
            $company = $this->em->find(Company::class, Uuid::fromString($d['company_id']));
            $populator = $this->populator($d['type']);
            $populate = static fn (): ?array => DeclarationFigures::fromData($d['type'], $populator->populate($company, $year, $month, $periodType));
            $atOne = $this->ronConverter->withMissingRateAsOne($populate);
            $recomputed = $populate();
        } catch (\Throwable $e) {
            $notes[] = $e->getMessage();
        }

        $fields = [];
        $rateEffect = false;
        foreach ($recomputed ?? $atOne ?? $filed ?? [] as $field => $unused) {
            $f = $filed[$field] ?? null;
            $r = $recomputed[$field] ?? null;
            $o = $atOne[$field] ?? null;
            $fields[$field] = [
                'filed' => $f,
                'recomputed' => $r,
                'recomputedOneToOne' => $o,
                'difference' => self::minus($r, $f),
                'rateEffect' => self::minus($r, $o),
                'other' => self::minus($o, $f),
            ];
            $rateEffect = $rateEffect || (float) self::minus($r, $o) !== 0.0;
        }

        return [
            'id' => $id,
            'companyId' => $d['company_id'],
            'type' => $d['type'],
            'period' => $periodType === 'quarterly' ? sprintf('%04d-Q%d', $year, (int) ceil($month / 3)) : sprintf('%04d-%02d', $year, $month),
            'status' => $d['status'],
            'submittedAt' => $d['submitted_at'],
            'origin' => $origin,
            'filedSource' => $source,
            'affectedInvoices' => array_sum($currencies),
            'currencies' => $currencies,
            'result' => match (true) {
                $recomputed === null => 'failed',
                $filed === null => 'no-figures',
                $rateEffect => $origin === 'storno' ? 'rate' : 'other-origin',
                default => 'no-effect',
            },
            'figures' => $fields,
            'notes' => $notes,
        ];
    }

    /**
     * The selection of InvoiceRepository::findForVatReturn(); for a D406 also the invoices paid in
     * the period, whose payments are converted with the rate of the invoice.
     *
     * @return array<string, int> invoices by currency
     */
    private function invoicesWithoutRate(string $companyId, string $type, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $sql = "SELECT i.id, UPPER(i.currency) AS currency FROM invoice i
                WHERE i.company_id = :company AND i.deleted_at IS NULL AND i.status NOT IN ('draft', 'cancelled', 'rejected', 'converted')
                  AND ((i.direction = 'outgoing' AND i.issue_date BETWEEN :fromDay AND :toDay) OR (i.direction = 'incoming' AND i.created_at BETWEEN :from AND :to))
                  AND " . self::WITHOUT_RATE;
        if ($type === 'd406') {
            $sql .= ' UNION SELECT i.id, UPPER(i.currency) FROM payment p JOIN invoice i ON i.id = p.invoice_id
                WHERE p.company_id = :company AND i.deleted_at IS NULL AND p.payment_date BETWEEN :fromDay AND :toDay AND ' . self::WITHOUT_RATE;
        }

        return array_map(intval(...), $this->em->getConnection()->fetchAllKeyValue(
            "SELECT t.currency, COUNT(*) FROM ($sql) t GROUP BY t.currency ORDER BY t.currency",
            [
                'company' => $companyId,
                'from' => $from->format('Y-m-d H:i:s'),
                'to' => $to->format('Y-m-d H:i:s'),
                'fromDay' => $from->format('Y-m-d'),
                'toDay' => $to->format('Y-m-d'),
            ],
        ));
    }

    private function populator(string $type): DeclarationDataPopulatorInterface
    {
        foreach ($this->populators as $populator) {
            if ($populator->supportsType($type)) {
                return $populator;
            }
        }
        throw new \LogicException('No populator for ' . $type);
    }

    private function storedXml(?string $path): ?string
    {
        try {
            return $path !== null && $this->defaultStorage->fileExists($path) ? $this->defaultStorage->read($path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function minus(?string $a, ?string $b): ?string
    {
        return $a === null || $b === null ? null : bcsub($a, $b, str_contains($a . $b, '.') ? 2 : 0);
    }

    /** @param array<string, mixed> $row */
    private function writeText(OutputInterface $output, array $row): void
    {
        $currencies = implode(',', array_map(static fn (string $c, int $n): string => $c . ':' . $n, array_keys($row['currencies']), $row['currencies']));
        $head = [$row['id'], $row['companyId'], $row['type'], $row['period'], $row['status'], $row['origin'], (string) $row['affectedInvoices'], $currencies];
        $note = implode('; ', $row['notes']);
        foreach ($row['figures'] ?: ['-' => []] as $field => $figures) {
            $values = array_map(static fn (?string $v): string => $v ?? '-', array_values($figures) ?: array_fill(0, 6, null));
            $output->writeln(implode("\t", [...$head, $field, ...$values, $note]), OutputInterface::OUTPUT_RAW);
        }
    }
}
