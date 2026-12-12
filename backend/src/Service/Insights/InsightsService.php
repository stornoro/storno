<?php

declare(strict_types=1);

namespace App\Service\Insights;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\Supplier;
use App\Enum\InvoiceDirection;
use App\Service\ExchangeRateService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * What an owner wants to know about a client, a supplier, one invoice or the month's purchases.
 *
 * Totals come from the summary tables kept by InsightsAggregator, so the cost of a page is the
 * number of months and items it shows, not the number of invoices behind them. The few reads of
 * the invoice table are bounded: the last twelve invoices of a partner, its open invoices, one
 * week of due dates, each on an index.
 *
 * Amounts are net of VAT and in the company's currency unless a field says otherwise. Balances
 * and due amounts include VAT, because that is what gets paid.
 */
final class InsightsService
{
    /** Fewer fully paid invoices than this say nothing reliable about how a client pays. */
    public const MIN_PAID_INVOICES = 5;
    public const MIN_USUAL_INVOICES = 5;
    private const MONTHS = 12;
    private const TOP_ITEMS = 5;
    /** A unit price counts as changed from this many percent up. */
    private const PRICE_CHANGE_PERCENT = 1.0;
    private const PRICE_TREND_ITEMS = 10;
    /** Thresholds of the "increases to check" list of the expenses report. */
    private const SIGNAL_TOTAL_PERCENT = 25.0;
    private const SIGNAL_TOTAL_RON = 1000.0;
    private const SIGNAL_PRICE_PERCENT = 10.0;
    private const SIGNAL_PRICE_RON = 500.0;
    /** Sizes of the lists of the month against normal report. */
    private const VS_NORMAL_PARTIES = 30;
    private const VS_NORMAL_MISSING = 5;
    /** A partner seen in fewer months than this is not expected every month, so it is never "missing". */
    private const MISSING_MIN_MONTHS = 3;

    public function __construct(
        private readonly Connection $conn,
        private readonly ExchangeRateService $exchangeRates,
    ) {
    }

    /** @return array<string, mixed> */
    public function forClient(Company $company, Client $client, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $companyId = $company->getId()->toRfc4122();
        $clientId = $client->getId()->toRfc4122();
        $money = $this->money($company);
        [$from, $to, $previousFrom] = $this->window($today);

        $rows = $this->partyRows($companyId, InsightsAggregator::CLIENT, $clientId, $previousFrom, $to);
        $current = array_filter($rows, static fn (array $r): bool => $r['month'] >= $from);
        $previous = array_filter($rows, static fn (array $r): bool => $r['month'] < $from);
        $net = array_sum(array_column($current, 'net_ron'));
        $companyNet = $this->companyNet($companyId, InsightsAggregator::CLIENT, $from, $to);

        $last = $this->conn->fetchOne(
            // Read off the end of the partner index. MAX() with these filters reads every invoice of the client.
            'SELECT i.issue_date FROM invoice i WHERE i.company_id = :c AND i.client_id = :p AND i.direction = \'outgoing\' AND ' . InsightsAggregator::eligibleSql() . ' ORDER BY i.issue_date DESC LIMIT 1',
            ['c' => $companyId, 'p' => $clientId],
        );

        return [
            'asOf' => $today->format('Y-m-d'),
            'currency' => $money['currency'],
            'period' => ['from' => $from, 'to' => $to],
            'updatedAt' => $this->updatedAt($rows),
            'payment' => [
                'avgDaysLate' => $this->average($current),
                'paidCount' => (int) array_sum(array_column($current, 'late_count')),
                'previousAvgDaysLate' => $this->average($previous),
                'previousPaidCount' => (int) array_sum(array_column($previous, 'late_count')),
                'minimum' => self::MIN_PAID_INVOICES,
                'points' => $this->paymentPoints($companyId, $clientId),
            ],
            'sales' => [
                'net' => $money['format']($net),
                'invoiceCount' => (int) array_sum(array_column($current, 'invoice_count')),
                'companyNet' => $money['format']($companyNet),
                'share' => $this->percentOf($net, $companyNet),
                'lastInvoiceDate' => $last ?: null,
                'daysSinceLastInvoice' => $last ? (int) (new \DateTimeImmutable((string) $last))->diff($today)->format('%r%a') : null,
            ],
            'monthly' => $this->monthly($current, $from, $money),
            'topItems' => $this->topItems($companyId, InsightsAggregator::CLIENT, $clientId, $from, $to, $net, $money),
        ];
    }

    /** @return array<string, mixed> */
    public function forSupplier(Company $company, Supplier $supplier, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $companyId = $company->getId()->toRfc4122();
        $supplierId = $supplier->getId()->toRfc4122();
        $money = $this->money($company);
        [$from, $to] = $this->window($today);

        $rows = $this->partyRows($companyId, InsightsAggregator::SUPPLIER, $supplierId, $from, $to);
        $net = array_sum(array_column($rows, 'net_ron'));
        $companyNet = $this->companyNet($companyId, InsightsAggregator::SUPPLIER, $from, $to);
        $monthly = $this->monthly($rows, $from, $money);
        $thisMonth = (float) $monthly[self::MONTHS - 1]['net'];
        $lastMonth = (float) $monthly[self::MONTHS - 2]['net'];

        $topItems = $this->topItems($companyId, InsightsAggregator::SUPPLIER, $supplierId, $from, $to, $net, $money, 30);
        $series = $this->priceSeries($companyId, $supplierId, array_column($topItems, 'hash'), $from, $to);
        $priceWatch = $this->priceWatch($series, array_column($topItems, 'name', 'hash'));
        if ($priceWatch !== null) {
            $priceWatch['unit'] = array_column($topItems, 'unit', 'hash')[$priceWatch['hash']] ?? null;
        }

        return [
            'asOf' => $today->format('Y-m-d'),
            'currency' => $money['currency'],
            'period' => ['from' => $from, 'to' => $to],
            'updatedAt' => $this->updatedAt($rows),
            'purchases' => [
                'net' => $money['format']($net),
                'invoiceCount' => (int) array_sum(array_column($rows, 'invoice_count')),
                'companyNet' => $money['format']($companyNet),
                'share' => $this->percentOf($net, $companyNet),
                'currentMonthNet' => $monthly[self::MONTHS - 1]['net'],
                'previousMonthNet' => $monthly[self::MONTHS - 2]['net'],
                'monthChangePercent' => $this->change($thisMonth, $lastMonth),
            ],
            'payable' => $this->openInvoices('supplier_id', $supplierId, $companyId, 'incoming', $today),
            'monthly' => $monthly,
            'topItems' => array_slice($topItems, 0, self::TOP_ITEMS),
            'priceWatch' => $priceWatch,
            'prices' => $this->priceTrends($series, $topItems),
            'periods' => $this->billedPeriods(array_slice($topItems, 0, self::TOP_ITEMS), $from, $to),
        ];
    }

    /** @return array<string, mixed> */
    public function forInvoice(Company $company, Invoice $invoice, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $companyId = $company->getId()->toRfc4122();
        $incoming = $invoice->getDirection() === InvoiceDirection::INCOMING;
        $partyColumn = $incoming ? 'supplier_id' : 'client_id';
        $partyId = $incoming ? $invoice->getSupplier()?->getId()?->toRfc4122() : $invoice->getClient()?->getId()?->toRfc4122();

        $result = [
            'asOf' => $today->format('Y-m-d'),
            'direction' => $incoming ? 'incoming' : 'outgoing',
            'currency' => $invoice->getCurrency(),
            'partyId' => $partyId,
            'usual' => $partyId ? $this->usualValue($companyId, $partyColumn, $partyId, $invoice) : null,
        ];

        if (!$incoming) {
            $result['expectedPayment'] = $partyId ? $this->expectedPayment($companyId, $partyId, $invoice, $today) : null;
            $result['exposure'] = $partyId ? $this->exposure($partyId, $companyId, $invoice->getCurrency(), $today) : null;

            return $result;
        }

        $result += $this->receivedLines($companyId, $partyId, $invoice);
        $result['dueWeek'] = $this->dueWeek($companyId, $invoice);

        return $result;
    }

    /**
     * Where the money went in one month: totals against the month before and the same month last
     * year, the largest suppliers and items, and the increases worth a look.
     *
     * @return array<string, mixed>
     */
    public function expenses(Company $company, string $month): array
    {
        $companyId = $company->getId()->toRfc4122();
        $money = $this->money($company);
        $monthStart = InsightsAggregator::monthStart($month);
        $date = new \DateTimeImmutable($monthStart);
        $previous = $date->modify('-1 month')->format('Y-m-d');
        $lastYear = $date->modify('-12 months')->format('Y-m-d');
        $from = $date->modify('-' . (self::MONTHS - 1) . ' months')->format('Y-m-d');

        $companyRows = $this->partyRows($companyId, InsightsAggregator::SUPPLIER, InsightsAggregator::ALL_PARTIES, $lastYear, $monthStart);
        $byMonth = array_column($companyRows, null, 'month');
        $net = (float) ($byMonth[$monthStart]['net_ron'] ?? 0);
        $previousNet = (float) ($byMonth[$previous]['net_ron'] ?? 0);
        $lastYearNet = isset($byMonth[$lastYear]) ? (float) $byMonth[$lastYear]['net_ron'] : null;
        $growth = $net - $previousNet;

        $suppliers = $this->conn->fetchAllAssociative(
            "SELECT c.party_id, COALESCE(s.name, '') AS name, c.net_ron, c.invoice_count, p.net_ron AS previous_net
             FROM party_month_stats c
             LEFT JOIN party_month_stats p ON p.company_id = c.company_id AND p.party_type = c.party_type AND p.party_id = c.party_id AND p.month = :previous
             LEFT JOIN supplier s ON s.id = c.party_id
             WHERE c.company_id = :c AND c.party_type = 'supplier' AND c.month = :month AND c.party_id <> '*'
             ORDER BY c.net_ron DESC LIMIT 5",
            ['c' => $companyId, 'month' => $monthStart, 'previous' => $previous],
        );
        $topSuppliers = array_map(fn (array $r): array => [
            'id' => $r['party_id'] === InsightsAggregator::NO_PARTY ? null : $r['party_id'],
            'name' => $r['name'],
            'net' => $money['format']($r['net_ron']),
            'invoiceCount' => (int) $r['invoice_count'],
            'previousNet' => $r['previous_net'] === null ? null : $money['format']($r['previous_net']),
            'changePercent' => $r['previous_net'] === null ? null : $this->change((float) $r['net_ron'], (float) $r['previous_net']),
            'share' => $this->percentOf((float) $r['net_ron'], $net),
            // How much of the month's growth this supplier accounts for; above 100 when others fell.
            'growthContribution' => $growth > 0 && $r['previous_net'] !== null ? $this->percentOf((float) $r['net_ron'] - (float) $r['previous_net'], $growth) : null,
        ], $suppliers);

        $items = $this->conn->fetchAllAssociative(
            "SELECT li.name, SUM(s.net_ron) AS net_ron, COUNT(DISTINCT s.party_id) AS suppliers, SUM(s.invoice_count) AS invoices
             FROM item_month_stats s INNER JOIN line_item li ON li.hash = s.item_hash
             WHERE s.company_id = :c AND s.party_type = 'supplier' AND s.month = :month
             GROUP BY li.name ORDER BY net_ron DESC LIMIT " . self::TOP_ITEMS,
            ['c' => $companyId, 'month' => $monthStart],
        );

        return [
            'month' => substr($monthStart, 0, 7),
            'currency' => $money['currency'],
            'updatedAt' => $this->updatedAt($companyRows),
            'total' => [
                'net' => $money['format']($net),
                'invoiceCount' => (int) ($byMonth[$monthStart]['invoice_count'] ?? 0),
                'previousMonthNet' => $money['format']($previousNet),
                'changePercent' => $this->change($net, $previousNet),
                'lastYearNet' => $lastYearNet === null ? null : $money['format']($lastYearNet),
                'yoyPercent' => $lastYearNet === null ? null : $this->change($net, $lastYearNet),
            ],
            'monthly' => $this->monthly(array_filter($companyRows, static fn (array $r): bool => $r['month'] >= $from), $from, $money),
            'topSuppliers' => $topSuppliers,
            'topItems' => array_map(fn (array $r): array => [
                'name' => $r['name'],
                'net' => $money['format']($r['net_ron']),
                'share' => $this->percentOf((float) $r['net_ron'], $net),
                'suppliers' => (int) $r['suppliers'],
                'invoiceCount' => (int) $r['invoices'],
            ], $items),
            'signals' => [...$this->totalSignals($companyId, $monthStart, $previous, $money), ...$this->priceSignals($companyId, $monthStart, $previous, $money)],
        ];
    }

    /**
     * Each partner's month against its normal month. Normal is the average net of the months in
     * which the partner had invoices, over the twelve months before the requested one. A month
     * without invoices is left out of the average, so a partner billed once a quarter is compared
     * with its usual invoice and not with a third of it.
     *
     * @param string $type InsightsAggregator::SUPPLIER or InsightsAggregator::CLIENT
     *
     * @return array<string, mixed>
     */
    public function vsNormal(Company $company, string $type, string $month): array
    {
        $companyId = $company->getId()->toRfc4122();
        $money = $this->money($company);
        $monthStart = InsightsAggregator::monthStart($month);
        $from = (new \DateTimeImmutable($monthStart))->modify('-' . self::MONTHS . ' months')->format('Y-m-d');

        // One grouped read of thirteen months. Both the primary key and the month index start with
        // (company, type), so it never leaves the company's rows of that type. The company row
        // ('*') comes back as one more group.
        $rows = $this->conn->fetchAllAssociative(
            'SELECT party_id,
                    SUM(CASE WHEN month = :month THEN net_ron ELSE 0 END) AS net_ron,
                    SUM(CASE WHEN month = :month THEN invoice_count ELSE 0 END) AS invoice_count,
                    SUM(CASE WHEN month < :month AND invoice_count > 0 THEN net_ron ELSE 0 END) AS earlier_net,
                    SUM(CASE WHEN month < :month AND invoice_count > 0 THEN 1 ELSE 0 END) AS months_seen,
                    MAX(updated_at) AS updated_at
             FROM party_month_stats
             WHERE company_id = :c AND party_type = :t AND month >= :from AND month <= :month
             GROUP BY party_id',
            ['c' => $companyId, 't' => $type, 'from' => $from, 'month' => $monthStart],
        );

        $total = ['net_ron' => 0, 'earlier_net' => 0, 'months_seen' => 0];
        $parties = [];
        $missing = [];
        foreach ($rows as $row) {
            $row['months_seen'] = (int) $row['months_seen'];
            $row['normal'] = $row['months_seen'] > 0 ? (float) $row['earlier_net'] / $row['months_seen'] : null;
            if ($row['party_id'] === InsightsAggregator::ALL_PARTIES) {
                $total = $row;
            } elseif ((float) $row['net_ron'] > 0) {
                $parties[] = $row;
            } elseif ((int) $row['invoice_count'] === 0 && $row['months_seen'] >= self::MISSING_MIN_MONTHS) {
                $missing[] = $row;
            }
        }
        usort($parties, static fn (array $a, array $b): int => [(float) $b['net_ron'], $a['party_id']] <=> [(float) $a['net_ron'], $b['party_id']]);
        usort($missing, static fn (array $a, array $b): int => [$b['normal'], $a['party_id']] <=> [$a['normal'], $b['party_id']]);
        $partyCount = count($parties);
        $othersNet = array_sum(array_column(array_slice($parties, self::VS_NORMAL_PARTIES), 'net_ron'));
        $parties = array_slice($parties, 0, self::VS_NORMAL_PARTIES);
        // A few spare candidates, because a partner deleted since then is not missing.
        $missing = array_slice($missing, 0, self::VS_NORMAL_MISSING * 4);

        $names = $this->partyNames($type, array_column([...$parties, ...$missing], 'party_id'));
        $missing = array_slice(array_values(array_filter(
            $missing,
            static fn (array $r): bool => $r['party_id'] === InsightsAggregator::NO_PARTY || isset($names[$r['party_id']]),
        )), 0, self::VS_NORMAL_MISSING);

        $net = (float) $total['net_ron'];
        $normal = (int) $total['months_seen'] > 0 ? (float) $total['earlier_net'] / (int) $total['months_seen'] : null;
        $id = static fn (string $partyId): ?string => $partyId === InsightsAggregator::NO_PARTY ? null : $partyId;

        return [
            'type' => $type,
            'month' => substr($monthStart, 0, 7),
            'currency' => $money['currency'],
            'updatedAt' => $this->updatedAt($rows),
            'windowMonths' => self::MONTHS,
            'total' => [
                'net' => $money['format']($net),
                'normal' => $normal === null ? null : $money['format']($normal),
                'changePercent' => $normal === null ? null : $this->change($net, $normal),
                'partyCount' => $partyCount,
            ],
            'parties' => array_map(fn (array $r): array => [
                'id' => $id($r['party_id']),
                'name' => $names[$r['party_id']] ?? '',
                'net' => $money['format']($r['net_ron']),
                'invoiceCount' => (int) $r['invoice_count'],
                'normal' => $r['normal'] === null ? null : $money['format']($r['normal']),
                'monthsSeen' => $r['months_seen'],
                'difference' => $r['normal'] === null ? null : $money['format']((float) $r['net_ron'] - $r['normal']),
                'changePercent' => $r['normal'] === null ? null : $this->change((float) $r['net_ron'], $r['normal']),
                'share' => $this->percentOf((float) $r['net_ron'], $net),
                'isNew' => $r['months_seen'] === 0,
            ], $parties),
            'othersNet' => $money['format']($othersNet),
            'missing' => array_map(fn (array $r): array => [
                'id' => $id($r['party_id']),
                'name' => $names[$r['party_id']] ?? '',
                'normal' => $money['format']($r['normal']),
                'monthsSeen' => $r['months_seen'],
            ], $missing),
        ];
    }

    // ── Shared reads ────────────────────────────────────────────────────

    /**
     * @param list<string> $partyIds
     *
     * @return array<string, string> name by id, for the partners that still exist
     */
    private function partyNames(string $type, array $partyIds): array
    {
        $partyIds = array_values(array_diff($partyIds, [InsightsAggregator::NO_PARTY, InsightsAggregator::ALL_PARTIES]));
        if ($partyIds === []) {
            return [];
        }
        $table = $type === InsightsAggregator::SUPPLIER ? 'supplier' : 'client';

        return $this->conn->fetchAllKeyValue(
            "SELECT id, COALESCE(name, '') FROM $table WHERE id IN (:ids) AND deleted_at IS NULL",
            ['ids' => $partyIds],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /** @return list<array<string, mixed>> */
    private function partyRows(string $companyId, string $type, string $partyId, string $from, string $to): array
    {
        return $this->conn->fetchAllAssociative(
            'SELECT month, invoice_count, net_ron, late_days_sum, late_count, updated_at FROM party_month_stats
             WHERE company_id = :c AND party_type = :t AND party_id = :p AND month >= :from AND month <= :to ORDER BY month',
            ['c' => $companyId, 't' => $type, 'p' => $partyId, 'from' => $from, 'to' => $to],
        );
    }

    private function companyNet(string $companyId, string $type, string $from, string $to): float
    {
        return array_sum(array_column($this->partyRows($companyId, $type, InsightsAggregator::ALL_PARTIES, $from, $to), 'net_ron'));
    }

    /**
     * @param array{currency: string, format: \Closure} $money
     *
     * @return list<array<string, mixed>>
     */
    private function topItems(string $companyId, string $type, string $partyId, string $from, string $to, float $partyNet, array $money, int $limit = self::TOP_ITEMS): array
    {
        $rows = $this->conn->fetchAllAssociative(
            "SELECT s.item_hash, COALESCE(li.name, '') AS name, li.unit, SUM(s.net_ron) AS net_ron, SUM(s.invoice_count) AS invoices, SUM(s.quantity) AS quantity
             FROM item_month_stats s LEFT JOIN line_item li ON li.hash = s.item_hash
             WHERE s.company_id = :c AND s.party_type = :t AND s.party_id = :p AND s.month >= :from AND s.month <= :to
             GROUP BY s.item_hash, li.name, li.unit ORDER BY net_ron DESC LIMIT " . $limit,
            ['c' => $companyId, 't' => $type, 'p' => $partyId, 'from' => $from, 'to' => $to],
        );

        return array_map(function (array $row, int $index) use ($partyNet, $money): array {
            $samples = $index < self::TOP_ITEMS ? $this->samples($row['item_hash']) : [];

            return [
                'hash' => $row['item_hash'],
                'name' => $row['name'],
                'unit' => $row['unit'],
                'net' => $money['format']($row['net_ron']),
                'share' => $this->percentOf((float) $row['net_ron'], $partyNet),
                'invoiceCount' => (int) $row['invoices'],
                'quantity' => (float) $row['quantity'],
                'grouped' => count($samples) > 1,
                'samples' => $samples,
            ];
        }, $rows, array_keys($rows));
    }

    /**
     * Up to three of the descriptions an item was built from, as they arrived, so the grouping
     * can be checked by eye. An item can have hundreds of thousands of lines, so nothing here
     * sorts or deduplicates them: the latest periods are read off the index, one line each.
     *
     * @return list<string>
     */
    private function samples(string $hash): array
    {
        $periods = $this->conn->fetchFirstColumn(
            'SELECT period_from FROM invoice_line WHERE item_hash = :h AND period_from IS NOT NULL GROUP BY period_from ORDER BY period_from DESC LIMIT 3',
            ['h' => $hash],
        );
        $samples = [];
        foreach ($periods as $period) {
            $samples[] = (string) $this->conn->fetchOne('SELECT description FROM invoice_line WHERE item_hash = :h AND period_from = :p LIMIT 1', ['h' => $hash, 'p' => $period]);
        }
        if ($samples === []) {
            $samples = $this->conn->fetchFirstColumn('SELECT description FROM invoice_line WHERE item_hash = :h LIMIT 20', ['h' => $hash]);
        }

        return array_slice(array_values(array_unique(array_map('strval', $samples))), 0, 3);
    }

    /** @return list<array<string, mixed>> the last twelve fully paid invoices, oldest first */
    private function paymentPoints(string $companyId, string $clientId): array
    {
        $rows = $this->conn->fetchAllAssociative(
            'SELECT i.id, i.number, i.issue_date, i.due_date,
                    COALESCE((SELECT MAX(p.payment_date) FROM payment p WHERE p.invoice_id = i.id), DATE(i.paid_at)) AS paid_on
             FROM invoice i
             WHERE i.company_id = :c AND i.client_id = :p AND i.direction = \'outgoing\' AND i.paid_at IS NOT NULL AND i.due_date IS NOT NULL AND i.total > 0 AND ' . InsightsAggregator::eligibleSql() . '
             ORDER BY i.issue_date DESC, i.id DESC LIMIT 12',
            ['c' => $companyId, 'p' => $clientId],
        );

        return array_map(static fn (array $r): array => [
            'invoiceId' => $r['id'],
            'number' => $r['number'],
            'issueDate' => $r['issue_date'],
            'dueDate' => $r['due_date'],
            'paidOn' => $r['paid_on'],
            'daysLate' => (int) (new \DateTimeImmutable($r['due_date']))->diff(new \DateTimeImmutable($r['paid_on']))->format('%r%a'),
        ], array_reverse($rows));
    }

    /**
     * Open invoices of a partner: what is owed in total, what is past due, and the next ones due.
     *
     * @return array<string, mixed>
     */
    private function openInvoices(string $column, string $partyId, string $companyId, string $direction, \DateTimeImmutable $today): array
    {
        $open = "i.$column = :p AND i.paid_at IS NULL AND i.company_id = :c AND i.direction = :d AND (i.total - i.amount_paid) > 0 AND " . InsightsAggregator::eligibleSql();
        $params = ['p' => $partyId, 'c' => $companyId, 'd' => $direction];
        $day = $today->format('Y-m-d');

        // Totals and the next few invoices are separate reads: a partner can have thousands open.
        $totals = $this->conn->fetchAllAssociative(
            "SELECT i.currency, COUNT(*) AS open_count, SUM(i.total - i.amount_paid) AS total,
                    SUM(CASE WHEN i.due_date < :today THEN i.total - i.amount_paid ELSE 0 END) AS overdue,
                    SUM(CASE WHEN i.due_date < :today THEN 1 ELSE 0 END) AS overdue_count
             FROM invoice i WHERE $open GROUP BY i.currency ORDER BY total DESC",
            $params + ['today' => $day],
        );
        $next = $this->conn->fetchAllAssociative(
            "SELECT i.id, i.number, i.due_date, i.currency, (i.total - i.amount_paid) AS balance
             FROM invoice i WHERE $open ORDER BY i.due_date IS NULL, i.due_date LIMIT 5",
            $params,
        );

        return [
            'openCount' => (int) array_sum(array_column($totals, 'open_count')),
            'overdueCount' => (int) array_sum(array_column($totals, 'overdue_count')),
            'totals' => array_map(static fn (array $t): array => [
                'currency' => $t['currency'],
                'total' => number_format((float) $t['total'], 2, '.', ''),
                'overdue' => number_format((float) $t['overdue'], 2, '.', ''),
            ], $totals),
            'next' => array_map(static fn (array $r): array => [
                'invoiceId' => $r['id'],
                'number' => $r['number'],
                'dueDate' => $r['due_date'],
                'balance' => number_format((float) $r['balance'], 2, '.', ''),
                'currency' => $r['currency'],
                'overdue' => $r['due_date'] !== null && $r['due_date'] < $day,
            ], $next),
        ];
    }

    // ── Supplier ────────────────────────────────────────────────────────

    /**
     * Unit price per month of each item bought from a supplier, one series per item and currency,
     * oldest month first. Months without a quantity or a positive net are left out.
     *
     * @param list<string> $hashes
     *
     * @return array<string, list<array<string, mixed>>> keyed "hash|currency"
     */
    private function priceSeries(string $companyId, string $supplierId, array $hashes, string $from, string $to): array
    {
        if ($hashes === []) {
            return [];
        }
        $rows = $this->conn->fetchAllAssociative(
            "SELECT item_hash, month, currency, quantity, net, net_ron FROM item_month_stats
             WHERE company_id = :c AND party_type = 'supplier' AND party_id = :p AND item_hash IN (:hashes) AND month >= :from AND month <= :to AND quantity > 0 AND net > 0
             ORDER BY item_hash, currency, month",
            ['c' => $companyId, 'p' => $supplierId, 'hashes' => $hashes, 'from' => $from, 'to' => $to],
            ['hashes' => ArrayParameterType::STRING],
        );
        $series = [];
        foreach ($rows as $row) {
            $series[$row['item_hash'] . '|' . $row['currency']][] = $row;
        }

        return $series;
    }

    /**
     * The item whose unit price rose the most in money terms between its last two months.
     *
     * @param array<string, list<array<string, mixed>>> $series
     * @param array<string, string>                     $names
     *
     * @return array<string, mixed>|null
     */
    private function priceWatch(array $series, array $names): ?array
    {
        $best = null;
        foreach ($series as $key => $points) {
            if (count($points) < 2) {
                continue;
            }
            [$hash, $currency] = explode('|', $key);
            $last = $points[count($points) - 1];
            $before = $points[count($points) - 2];
            $price = (float) $last['net'] / (float) $last['quantity'];
            $previousPrice = (float) $before['net'] / (float) $before['quantity'];
            $changePercent = $this->change($price, $previousPrice);
            if ($changePercent === null || $changePercent < self::PRICE_CHANGE_PERCENT) {
                continue;
            }
            $impact = ($price - $previousPrice) * (float) $last['quantity'];
            if ($best === null || $impact > $best['impactValue']) {
                $best = [
                    'hash' => $hash,
                    'name' => $names[$hash] ?? '',
                    'currency' => $currency,
                    'unitPrice' => number_format($price, 2, '.', ''),
                    'previousPrice' => number_format($previousPrice, 2, '.', ''),
                    'month' => substr($last['month'], 0, 7),
                    'previousMonth' => substr($before['month'], 0, 7),
                    'changePercent' => $changePercent,
                    'quantity' => (float) $last['quantity'],
                    'impact' => number_format($impact, 2, '.', ''),
                    'impactValue' => $impact,
                    'history' => array_map(static fn (array $p): array => [
                        'month' => substr($p['month'], 0, 7),
                        'unitPrice' => number_format((float) $p['net'] / (float) $p['quantity'], 2, '.', ''),
                        'quantity' => (float) $p['quantity'],
                    ], array_slice($points, -6)),
                ];
            }
        }
        unset($best['impactValue']);

        return $best;
    }

    /**
     * How the supplier's prices moved over the window: for each item bought in at least two
     * months, its first and last unit price, the change between them and the change at the last
     * invoice, plus how many items went up, down or stayed, and the change across all of them
     * weighted by what was spent on each. Items keep the order of what was spent on them.
     *
     * @param array<string, list<array<string, mixed>>> $series
     * @param list<array<string, mixed>>                $topItems
     *
     * @return array<string, mixed>|null
     */
    private function priceTrends(array $series, array $topItems): ?array
    {
        $items = [];
        $weighted = 0.0;
        $weights = 0.0;
        $counts = ['up' => 0, 'down' => 0, 'stable' => 0];
        foreach ($topItems as $item) {
            foreach ($series as $key => $points) {
                [$hash, $currency] = explode('|', $key);
                if ($hash !== $item['hash'] || count($points) < 2) {
                    continue;
                }
                $price = static fn (array $p): float => (float) $p['net'] / (float) $p['quantity'];
                $first = $points[0];
                $last = $points[count($points) - 1];
                $before = $points[count($points) - 2];
                $changePercent = $this->change($price($last), $price($first));
                if ($changePercent === null) {
                    continue;
                }
                $direction = $changePercent >= self::PRICE_CHANGE_PERCENT ? 'up' : ($changePercent <= -self::PRICE_CHANGE_PERCENT ? 'down' : 'stable');
                ++$counts[$direction];
                // weights in RON, so items billed in different currencies add up
                $spent = array_sum(array_map(static fn (array $p): float => (float) $p['net_ron'], $points));
                $weighted += $changePercent * $spent;
                $weights += $spent;
                $items[] = [
                    'hash' => $hash,
                    'name' => $item['name'],
                    'unit' => $item['unit'],
                    'currency' => $currency,
                    'firstMonth' => substr($first['month'], 0, 7),
                    'firstPrice' => number_format($price($first), 2, '.', ''),
                    'lastMonth' => substr($last['month'], 0, 7),
                    'lastPrice' => number_format($price($last), 2, '.', ''),
                    'changePercent' => $changePercent,
                    'lastChangePercent' => $this->change($price($last), $price($before)),
                    'direction' => $direction,
                    'history' => array_map(static fn (array $p): array => [
                        'month' => substr($p['month'], 0, 7),
                        'unitPrice' => number_format((float) $p['net'] / (float) $p['quantity'], 2, '.', ''),
                    ], $points),
                ];
            }
        }
        if ($items === []) {
            return null;
        }

        return [
            'items' => array_slice($items, 0, self::PRICE_TREND_ITEMS),
            'up' => $counts['up'],
            'down' => $counts['down'],
            'stable' => $counts['stable'],
            'avgChangePercent' => $weights > 0 ? round($weighted / $weights, 1) : null,
        ];
    }

    /**
     * The periods a recurring item was billed for, from the dates in its descriptions: one entry
     * per month a period started in, with the months that are missing or billed more than once.
     * Looks at the largest item that names periods at all.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>|null
     */
    private function billedPeriods(array $items, string $from, string $to): ?array
    {
        foreach ($items as $item) {
            $rows = $this->conn->fetchAllAssociative(
                'SELECT il.period_from, il.period_to, COUNT(DISTINCT il.invoice_id) AS invoices
                 FROM invoice_line il INNER JOIN invoice i ON i.id = il.invoice_id
                 WHERE il.item_hash = :h AND il.period_from >= :from AND il.period_from <= :to AND ' . InsightsAggregator::eligibleSql() . '
                 GROUP BY il.period_from, il.period_to ORDER BY il.period_from',
                ['h' => $item['hash'], 'from' => (new \DateTimeImmutable($from))->modify('-1 month')->format('Y-m-d'), 'to' => (new \DateTimeImmutable($to))->modify('last day of this month')->format('Y-m-d')],
            );
            if (count($rows) < 3) {
                continue;
            }
            // An item billed on many invoices every month (one per site, per contract) has no
            // "one period, one invoice" rhythm to check, so a second invoice means nothing.
            $counts = array_map('intval', array_column($rows, 'invoices'));
            sort($counts);
            if ($counts[intdiv(count($counts), 2)] > 1) {
                continue;
            }

            $perMonth = [];
            foreach ($rows as $row) {
                $perMonth[substr($row['period_from'], 0, 7)][] = $row;
            }
            $first = new \DateTimeImmutable(array_key_first($perMonth) . '-01');
            $last = new \DateTimeImmutable(array_key_last($perMonth) . '-01');
            $months = [];
            for ($m = $first; $m <= $last; $m = $m->modify('+1 month')) {
                $key = $m->format('Y-m');
                $periods = $perMonth[$key] ?? [];
                $invoices = (int) array_sum(array_column($periods, 'invoices'));
                $months[] = [
                    'month' => $key,
                    'invoices' => $invoices,
                    'status' => $invoices === 0 ? 'missing' : ($invoices > 1 ? 'repeated' : 'ok'),
                    'periods' => array_map(static fn (array $p): array => ['from' => $p['period_from'], 'to' => $p['period_to'], 'invoices' => (int) $p['invoices']], $periods),
                ];
            }

            return [
                'hash' => $item['hash'],
                'name' => $item['name'],
                'months' => $months,
                'missing' => array_values(array_column(array_filter($months, static fn (array $m): bool => $m['status'] === 'missing'), 'month')),
                'repeated' => array_values(array_column(array_filter($months, static fn (array $m): bool => $m['status'] === 'repeated'), 'month')),
            ];
        }

        return null;
    }

    // ── Invoice ─────────────────────────────────────────────────────────

    /**
     * How this invoice compares with the partner's usual one: the median of the up to eleven
     * invoices issued before it in the same currency, and the series to draw.
     *
     * @return array<string, mixed>
     */
    private function usualValue(string $companyId, string $column, string $partyId, Invoice $invoice): array
    {
        $issueDate = $invoice->getIssueDate()?->format('Y-m-d') ?? date('Y-m-d');
        $rows = $this->conn->fetchAllAssociative(
            "SELECT i.id, i.number, i.issue_date, i.subtotal FROM invoice i
             WHERE i.company_id = :c AND i.$column = :p AND i.direction = :d AND i.currency = :cur AND i.id <> :id AND i.issue_date <= :date AND i.subtotal > 0 AND " . InsightsAggregator::eligibleSql() . '
             ORDER BY i.issue_date DESC, i.id DESC LIMIT 11',
            ['c' => $companyId, 'p' => $partyId, 'd' => $invoice->getDirection()?->value, 'cur' => $invoice->getCurrency(), 'id' => $invoice->getId()->toRfc4122(), 'date' => $issueDate],
        );
        $values = array_map('floatval', array_column($rows, 'subtotal'));
        sort($values);
        $count = count($values);
        $median = $count === 0 ? null : ($count % 2 ? $values[intdiv($count, 2)] : ($values[$count / 2 - 1] + $values[$count / 2]) / 2);
        $net = (float) $invoice->getSubtotal();
        $enough = $count >= self::MIN_USUAL_INVOICES;

        $history = array_map(static fn (array $r): array => [
            'invoiceId' => $r['id'], 'number' => $r['number'], 'issueDate' => $r['issue_date'], 'net' => number_format((float) $r['subtotal'], 2, '.', ''), 'current' => false,
        ], array_reverse($rows));
        $history[] = ['invoiceId' => $invoice->getId()->toRfc4122(), 'number' => $invoice->getNumber(), 'issueDate' => $issueDate, 'net' => number_format($net, 2, '.', ''), 'current' => true];

        return [
            'net' => number_format($net, 2, '.', ''),
            'median' => $median === null ? null : number_format($median, 2, '.', ''),
            'basedOn' => $count,
            'minimum' => self::MIN_USUAL_INVOICES,
            'differencePercent' => $enough && $median !== null ? $this->change($net, $median) : null,
            'history' => $history,
        ];
    }

    /**
     * When an unpaid invoice will probably be paid: its due date moved by the client's average
     * delay over the last twelve months. An estimate from history, never a promise.
     *
     * @return array<string, mixed>|null
     */
    private function expectedPayment(string $companyId, string $clientId, Invoice $invoice, \DateTimeImmutable $today): ?array
    {
        if ($invoice->getPaidAt() !== null || $invoice->getDueDate() === null || (float) $invoice->getBalance() <= 0) {
            return null;
        }
        [$from, $to] = $this->window($today);
        $rows = $this->partyRows($companyId, InsightsAggregator::CLIENT, $clientId, $from, $to);
        $count = (int) array_sum(array_column($rows, 'late_count'));
        $average = $this->average($rows);
        if ($average === null) {
            return ['date' => null, 'dueDate' => $invoice->getDueDate()->format('Y-m-d'), 'avgDaysLate' => null, 'basedOn' => $count, 'minimum' => self::MIN_PAID_INVOICES, 'passed' => false];
        }
        $date = \DateTimeImmutable::createFromInterface($invoice->getDueDate())->modify(sprintf('%+d days', (int) round($average)));

        return [
            'date' => $date->format('Y-m-d'),
            'dueDate' => $invoice->getDueDate()->format('Y-m-d'),
            'avgDaysLate' => $average,
            'basedOn' => $count,
            'minimum' => self::MIN_PAID_INVOICES,
            'passed' => $date < $today,
        ];
    }

    /** @return array<string, mixed> what the client owes in the invoice's currency, VAT included */
    private function exposure(string $clientId, string $companyId, string $currency, \DateTimeImmutable $today): array
    {
        $row = $this->conn->fetchAssociative(
            'SELECT COALESCE(SUM(i.total - i.amount_paid), 0) AS balance,
                    COALESCE(SUM(CASE WHEN i.due_date < :today THEN i.total - i.amount_paid ELSE 0 END), 0) AS overdue,
                    COUNT(*) AS open_count
             FROM invoice i
             WHERE i.client_id = :p AND i.paid_at IS NULL AND i.company_id = :c AND i.direction = \'outgoing\' AND i.currency = :cur AND (i.total - i.amount_paid) > 0 AND ' . InsightsAggregator::eligibleSql(),
            ['p' => $clientId, 'c' => $companyId, 'cur' => $currency, 'today' => $today->format('Y-m-d')],
        );

        return [
            'currency' => $currency,
            'balance' => number_format((float) $row['balance'], 2, '.', ''),
            'overdue' => number_format((float) $row['overdue'], 2, '.', ''),
            'openCount' => (int) $row['open_count'],
        ];
    }

    /**
     * The lines of a received invoice under their clean names, largest first, and the ones whose
     * unit price rose against the item's last month of purchases from the same supplier.
     *
     * @return array{lines: list<array<string, mixed>>, priceChanges: list<array<string, mixed>>}
     */
    private function receivedLines(string $companyId, ?string $supplierId, Invoice $invoice): array
    {
        $lines = $this->conn->fetchAllAssociative(
            "SELECT il.id, il.description, il.item_hash, COALESCE(li.name, il.description) AS name, il.unit_of_measure, il.quantity, il.unit_price, il.line_total, il.period_from, il.period_to
             FROM invoice_line il LEFT JOIN line_item li ON li.hash = il.item_hash WHERE il.invoice_id = :id ORDER BY il.line_total DESC LIMIT 200",
            ['id' => $invoice->getId()->toRfc4122()],
        );
        $net = array_sum(array_map('floatval', array_column($lines, 'line_total')));
        $month = InsightsAggregator::monthStart($invoice->getIssueDate()?->format('Y-m-d') ?? date('Y-m-d'));

        $history = [];
        $hashes = array_values(array_unique(array_filter(array_column($lines, 'item_hash'))));
        if ($hashes !== [] && $supplierId !== null) {
            $rows = $this->conn->fetchAllAssociative(
                "SELECT item_hash, month, quantity, net FROM item_month_stats
                 WHERE company_id = :c AND party_type = 'supplier' AND party_id = :p AND item_hash IN (:hashes) AND currency = :cur AND month < :month AND month >= :from AND quantity > 0 AND net > 0
                 ORDER BY item_hash, month",
                ['c' => $companyId, 'p' => $supplierId, 'hashes' => $hashes, 'cur' => $invoice->getCurrency(), 'month' => $month, 'from' => (new \DateTimeImmutable($month))->modify('-12 months')->format('Y-m-d')],
                ['hashes' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $history[$row['item_hash']][] = ['month' => substr($row['month'], 0, 7), 'unitPrice' => (float) $row['net'] / (float) $row['quantity']];
            }
        }

        $priceChanges = [];
        foreach ($lines as $line) {
            $points = $history[$line['item_hash']] ?? [];
            $price = (float) $line['unit_price'];
            $quantity = (float) $line['quantity'];
            if ($points === [] || $price <= 0 || $quantity <= 0) {
                continue;
            }
            $previous = $points[count($points) - 1];
            $changePercent = $this->change($price, $previous['unitPrice']);
            if ($changePercent === null || abs($changePercent) < self::PRICE_CHANGE_PERCENT) {
                continue;
            }
            $priceChanges[] = [
                'lineId' => $line['id'],
                'name' => $line['name'],
                'unit' => $line['unit_of_measure'],
                'unitPrice' => number_format($price, 2, '.', ''),
                'previousPrice' => number_format($previous['unitPrice'], 2, '.', ''),
                'previousMonth' => $previous['month'],
                'changePercent' => $changePercent,
                'quantity' => $quantity,
                'impact' => number_format(($price - $previous['unitPrice']) * $quantity, 2, '.', ''),
                'history' => [
                    ...array_map(static fn (array $p): array => ['month' => $p['month'], 'unitPrice' => number_format($p['unitPrice'], 2, '.', ''), 'current' => false], array_slice($points, -5)),
                    ['month' => substr($month, 0, 7), 'unitPrice' => number_format($price, 2, '.', ''), 'current' => true],
                ],
            ];
        }
        usort($priceChanges, static fn (array $a, array $b): int => (float) $b['impact'] <=> (float) $a['impact']);

        return [
            'lines' => array_map(fn (array $line): array => [
                'lineId' => $line['id'],
                'name' => $line['name'],
                'unit' => $line['unit_of_measure'],
                'quantity' => (float) $line['quantity'],
                'unitPrice' => number_format((float) $line['unit_price'], 2, '.', ''),
                'net' => number_format((float) $line['line_total'], 2, '.', ''),
                'share' => $this->percentOf((float) $line['line_total'], $net),
                'period' => $line['period_from'] ? ['from' => $line['period_from'], 'to' => $line['period_to']] : null,
            ], array_slice($lines, 0, 10)),
            'priceChanges' => $priceChanges,
        ];
    }

    /**
     * What else falls due in the week of this invoice's due date, across every supplier, per day.
     * Amounts include VAT and are in the invoice's currency; other currencies are left out.
     *
     * @return array<string, mixed>|null
     */
    private function dueWeek(string $companyId, Invoice $invoice): ?array
    {
        if ($invoice->getDueDate() === null) {
            return null;
        }
        $due = \DateTimeImmutable::createFromInterface($invoice->getDueDate());
        $monday = $due->modify('monday this week');
        $sunday = $monday->modify('+6 days');
        $rows = $this->conn->fetchAllKeyValue(
            'SELECT i.due_date, SUM(i.total - i.amount_paid) FROM invoice i
             WHERE i.company_id = :c AND i.deleted_at IS NULL AND i.due_date >= :from AND i.due_date <= :to AND i.direction = \'incoming\' AND i.paid_at IS NULL AND i.currency = :cur AND i.id <> :id AND (i.total - i.amount_paid) > 0 AND ' . InsightsAggregator::eligibleSql() . '
             GROUP BY i.due_date',
            ['c' => $companyId, 'from' => $monday->format('Y-m-d'), 'to' => $sunday->format('Y-m-d'), 'cur' => $invoice->getCurrency(), 'id' => $invoice->getId()->toRfc4122()],
        );
        $own = $invoice->getPaidAt() === null ? max(0.0, (float) $invoice->getBalance()) : 0.0;
        $days = [];
        $others = 0.0;
        for ($day = $monday; $day <= $sunday; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $other = (float) ($rows[$key] ?? 0);
            $others += $other;
            $isDue = $key === $due->format('Y-m-d');
            $days[] = ['date' => $key, 'others' => number_format($other, 2, '.', ''), 'current' => number_format($isDue ? $own : 0, 2, '.', '')];
        }

        return [
            'from' => $monday->format('Y-m-d'),
            'to' => $sunday->format('Y-m-d'),
            'currency' => $invoice->getCurrency(),
            'current' => number_format($own, 2, '.', ''),
            'others' => number_format($others, 2, '.', ''),
            'total' => number_format($own + $others, 2, '.', ''),
            'days' => $days,
        ];
    }

    // ── Expenses signals ────────────────────────────────────────────────

    /**
     * @param array{currency: string, format: \Closure} $money
     *
     * @return list<array<string, mixed>> suppliers whose month grew by a lot, largest increase first
     */
    private function totalSignals(string $companyId, string $month, string $previous, array $money): array
    {
        $rows = $this->conn->fetchAllAssociative(
            "SELECT c.party_id, COALESCE(s.name, '') AS name, c.net_ron, p.net_ron AS previous_net
             FROM party_month_stats c
             INNER JOIN party_month_stats p ON p.company_id = c.company_id AND p.party_type = c.party_type AND p.party_id = c.party_id AND p.month = :previous
             LEFT JOIN supplier s ON s.id = c.party_id
             WHERE c.company_id = :c AND c.party_type = 'supplier' AND c.month = :month AND c.party_id NOT IN ('*', '-')
               AND p.net_ron > 0 AND c.net_ron - p.net_ron >= :minDelta AND c.net_ron >= p.net_ron * :minRatio
             ORDER BY c.net_ron - p.net_ron DESC LIMIT 3",
            ['c' => $companyId, 'month' => $month, 'previous' => $previous, 'minDelta' => self::SIGNAL_TOTAL_RON, 'minRatio' => 1 + self::SIGNAL_TOTAL_PERCENT / 100],
        );

        return array_map(fn (array $r): array => [
            'kind' => 'total',
            'supplierId' => $r['party_id'],
            'supplierName' => $r['name'],
            'item' => null,
            'changePercent' => $this->change((float) $r['net_ron'], (float) $r['previous_net']),
            'amount' => $money['format']((float) $r['net_ron'] - (float) $r['previous_net']),
        ], $rows);
    }

    /**
     * @param array{currency: string, format: \Closure} $money
     *
     * @return list<array<string, mixed>> items that cost more per unit than the month before, by what the rise costs
     */
    private function priceSignals(string $companyId, string $month, string $previous, array $money): array
    {
        $rows = $this->conn->fetchAllAssociative(
            "SELECT c.party_id, COALESCE(s.name, '') AS supplier_name, COALESCE(li.name, '') AS item, c.currency,
                    c.net / c.quantity AS price, p.net / p.quantity AS previous_price,
                    (c.net / c.quantity - p.net / p.quantity) * c.quantity * (c.net_ron / c.net) AS impact_ron
             FROM item_month_stats c
             INNER JOIN item_month_stats p ON p.company_id = c.company_id AND p.party_type = c.party_type AND p.party_id = c.party_id AND p.item_hash = c.item_hash AND p.currency = c.currency AND p.month = :previous
             LEFT JOIN line_item li ON li.hash = c.item_hash
             LEFT JOIN supplier s ON s.id = c.party_id
             WHERE c.company_id = :c AND c.party_type = 'supplier' AND c.month = :month AND c.quantity > 0 AND p.quantity > 0 AND c.net > 0 AND p.net > 0
               AND c.net / c.quantity >= (p.net / p.quantity) * :minRatio
               AND (c.net / c.quantity - p.net / p.quantity) * c.quantity * (c.net_ron / c.net) >= :minImpact
             ORDER BY impact_ron DESC LIMIT 3",
            ['c' => $companyId, 'month' => $month, 'previous' => $previous, 'minRatio' => 1 + self::SIGNAL_PRICE_PERCENT / 100, 'minImpact' => self::SIGNAL_PRICE_RON],
        );

        return array_map(fn (array $r): array => [
            'kind' => 'price',
            'supplierId' => $r['party_id'] === InsightsAggregator::NO_PARTY ? null : $r['party_id'],
            'supplierName' => $r['supplier_name'],
            'item' => $r['item'],
            'changePercent' => $this->change((float) $r['price'], (float) $r['previous_price']),
            'amount' => $money['format']((float) $r['impact_ron']),
        ], $rows);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string, 2: string} first month of the window, its last month, first month of the window before it */
    private function window(\DateTimeImmutable $today): array
    {
        $to = $today->modify('first day of this month');
        $from = $to->modify('-' . (self::MONTHS - 1) . ' months');

        return [$from->format('Y-m-d'), $to->format('Y-m-d'), $from->modify('-' . self::MONTHS . ' months')->format('Y-m-d')];
    }

    /**
     * Twelve entries from $from on, with zero for the months that have no row.
     *
     * @param iterable<array<string, mixed>>            $rows
     * @param array{currency: string, format: \Closure} $money
     *
     * @return list<array{month: string, net: string, invoiceCount: int}>
     */
    private function monthly(iterable $rows, string $from, array $money): array
    {
        $byMonth = [];
        foreach ($rows as $row) {
            $byMonth[$row['month']] = $row;
        }
        $months = [];
        $month = new \DateTimeImmutable($from);
        for ($i = 0; $i < self::MONTHS; $i++, $month = $month->modify('+1 month')) {
            $row = $byMonth[$month->format('Y-m-d')] ?? null;
            $months[] = ['month' => $month->format('Y-m'), 'net' => $money['format']($row['net_ron'] ?? 0), 'invoiceCount' => (int) ($row['invoice_count'] ?? 0)];
        }

        return $months;
    }

    /** @param iterable<array<string, mixed>> $rows average days late, or null below the minimum of paid invoices */
    private function average(iterable $rows): ?float
    {
        $days = 0;
        $count = 0;
        foreach ($rows as $row) {
            $days += (int) $row['late_days_sum'];
            $count += (int) $row['late_count'];
        }

        return $count >= self::MIN_PAID_INVOICES ? round($days / $count, 1) : null;
    }

    private function percentOf(float $part, float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /** Percent change against a base; null without a positive base, so nothing shows an infinite rise. */
    private function change(float $value, float $base): ?float
    {
        return $base > 0 ? round(($value / $base - 1) * 100, 1) : null;
    }

    /** @param array<array<string, mixed>> $rows */
    private function updatedAt(array $rows): ?string
    {
        $stamps = array_filter(array_column($rows, 'updated_at'));

        return $stamps === [] ? null : (new \DateTimeImmutable(max($stamps)))->format(\DATE_ATOM);
    }

    /**
     * The summary tables hold RON. A company that reports in another currency gets the amounts
     * converted at today's BNR rate, the same way the dashboard does.
     *
     * @return array{currency: string, format: \Closure(float|string|int): string}
     */
    private function money(Company $company): array
    {
        $currency = $company->getDefaultCurrency() ?? 'RON';
        $rate = $currency === 'RON' ? 1.0 : ($this->exchangeRates->getRate($currency) ?? 1.0);
        if ($rate <= 0) {
            $rate = 1.0;
        }

        return [
            'currency' => $currency,
            'format' => static fn (float|string|int $ron): string => number_format((float) $ron / $rate, 2, '.', ''),
        ];
    }
}
