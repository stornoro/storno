<?php

declare(strict_types=1);

namespace App\Service\Insights;

use App\Entity\Company;
use App\Entity\Product;
use App\Service\ExchangeRateService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * What the company sold and bought under one product, read from the invoice lines linked to it
 * through product_id. A line that only resembles the product by name is never counted: the link
 * is the proof. Amounts are net of VAT, in the company's currency, at the rate of each invoice.
 */
final class ProductInsightsService
{
    private const MONTHS = 12;
    private const TOP_PARTIES = 5;
    private const DIRECTIONS = ['outgoing' => 'sales', 'incoming' => 'purchases'];

    private const FROM = 'FROM invoice_line il
        JOIN invoice i ON i.id = il.invoice_id
        LEFT JOIN client c ON c.id = i.client_id
        LEFT JOIN supplier s ON s.id = i.supplier_id';
    private const PARTY_ID = "(CASE WHEN i.direction = 'outgoing' THEN i.client_id ELSE i.supplier_id END)";
    private const PARTY_NAME = "(CASE WHEN i.direction = 'outgoing' THEN COALESCE(c.name, i.receiver_name) ELSE COALESCE(s.name, i.sender_name) END)";

    public function __construct(
        private readonly Connection $conn,
        private readonly ExchangeRateService $exchangeRates,
    ) {
    }

    /** @return array<string, mixed> */
    public function forProduct(Company $company, Product $product, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $to = $today->modify('first day of this month');
        $from = $to->modify('-' . (self::MONTHS - 1) . ' months');
        $money = $this->money($company);
        $where = $this->where();
        $params = [
            'p' => $product->getId()->toRfc4122(),
            'c' => $company->getId()->toRfc4122(),
        ];
        $window = $params + ['from' => $from->format('Y-m-d'), 'until' => $to->modify('+1 month')->format('Y-m-d')];
        $inWindow = "$where AND i.issue_date >= :from AND i.issue_date < :until";
        $rate = $this->rateSql();

        $monthly = $this->conn->fetchAllAssociative(
            "SELECT i.direction, DATE_FORMAT(i.issue_date, '%Y-%m') AS month, SUM(il.line_total * $rate) AS net, COUNT(DISTINCT i.id) AS invoices
             " . self::FROM . " WHERE $inWindow GROUP BY i.direction, month",
            $window,
        );
        $parties = $this->conn->fetchAllAssociative(
            'SELECT i.direction, ' . self::PARTY_ID . ' AS party_id, ' . self::PARTY_NAME . " AS party_name,
                    SUM(il.line_total * $rate) AS net, SUM(il.quantity) AS quantity, COUNT(DISTINCT i.id) AS invoices
             " . self::FROM . " WHERE $inWindow GROUP BY i.direction, party_id, party_name ORDER BY net DESC",
            $window,
        );
        $units = $this->conn->fetchAllAssociative(
            'SELECT i.direction, i.currency, il.unit_of_measure AS unit, SUM(il.quantity) AS quantity, SUM(il.line_total) AS net
             ' . self::FROM . " WHERE $inWindow GROUP BY i.direction, i.currency, il.unit_of_measure",
            $window,
        );
        $allTime = $this->conn->fetchAllAssociativeIndexed(
            'SELECT i.direction, MAX(i.issue_date) AS last_date, COUNT(DISTINCT i.id) AS invoices
             ' . self::FROM . " WHERE $where GROUP BY i.direction",
            $params,
        );

        $result = [
            'asOf' => $today->format('Y-m-d'),
            'currency' => $money['currency'],
            'period' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        ];
        foreach (self::DIRECTIONS as $direction => $key) {
            $pick = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $r): bool => $r['direction'] === $direction));
            $result[$key] = $this->side($pick($monthly), $pick($parties), $pick($units), $allTime[$direction] ?? null, $from, $money);
        }

        return $result;
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int, documents: int, page: int, limit: int}
     */
    public function lines(Company $company, Product $product, int $page, int $limit, ?string $direction = null, ?string $search = null): array
    {
        $where = $this->where();
        $params = [
            'p' => $product->getId()->toRfc4122(),
            'c' => $company->getId()->toRfc4122(),
        ];
        if ($direction !== null) {
            $where .= ' AND i.direction = :d';
            $params['d'] = $direction;
        }
        if ($search !== null) {
            $where .= ' AND (i.number LIKE :s OR il.description LIKE :s OR ' . self::PARTY_NAME . ' LIKE :s)';
            $params['s'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        $counts = $this->conn->fetchAssociative(
            'SELECT COUNT(*) AS total, COUNT(DISTINCT i.id) AS documents ' . self::FROM . " WHERE $where",
            $params,
        ) ?: ['total' => 0, 'documents' => 0];

        $rows = $this->conn->fetchAllAssociative(
            'SELECT il.id, il.description, il.quantity, il.unit_of_measure, il.unit_price, il.line_total,
                    i.id AS invoice_id, i.number, i.issue_date, i.direction, i.currency, i.status, i.paid_at,
                    ' . self::PARTY_ID . ' AS party_id, ' . self::PARTY_NAME . ' AS party_name
             ' . self::FROM . " WHERE $where
             ORDER BY i.issue_date DESC, i.number DESC, il.id
             LIMIT " . $limit . ' OFFSET ' . (($page - 1) * $limit),
            $params,
        );

        return [
            'data' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'invoiceId' => $row['invoice_id'],
                'number' => $row['number'],
                'issueDate' => $row['issue_date'] ? substr((string) $row['issue_date'], 0, 10) : null,
                'direction' => $row['direction'],
                'status' => $row['status'],
                'paid' => $row['paid_at'] !== null,
                'partyId' => $row['party_id'],
                'partyName' => $row['party_name'],
                'description' => $row['description'],
                'quantity' => (float) $row['quantity'],
                'unit' => $row['unit_of_measure'],
                'unitPrice' => $row['unit_price'],
                'lineTotal' => $row['line_total'],
                'currency' => $row['currency'],
            ], $rows),
            'total' => (int) $counts['total'],
            'documents' => (int) $counts['documents'],
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * How many products of the catalogue fall under each quick filter of the list page.
     *
     * @return array{all: int, active: int, services: int, anaf: int, uncategorized: int, unused: int}
     */
    public function catalogCounts(Company $company): array
    {
        $row = $this->conn->fetchAssociative(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(p.is_active = 1), 0) AS active,
                    COALESCE(SUM(p.is_service = 1), 0) AS services,
                    COALESCE(SUM(p.source = 'anaf_sync'), 0) AS anaf,
                    COALESCE(SUM(p.category_id IS NULL), 0) AS uncategorized,
                    COALESCE(SUM(NOT EXISTS (SELECT 1 FROM invoice_line il WHERE il.product_id = p.id)), 0) AS unused
             FROM product p WHERE p.company_id = :c AND p.deleted_at IS NULL",
            ['c' => $company->getId()->toRfc4122()],
        ) ?: [];

        return [
            'all' => (int) ($row['total'] ?? 0),
            'active' => (int) ($row['active'] ?? 0),
            'services' => (int) ($row['services'] ?? 0),
            'anaf' => (int) ($row['anaf'] ?? 0),
            'uncategorized' => (int) ($row['uncategorized'] ?? 0),
            'unused' => (int) ($row['unused'] ?? 0),
        ];
    }

    /**
     * Issue date of the latest invoice that counts, for each of the given products. One query for a
     * whole page of the list; a product without such an invoice is left out.
     *
     * @param list<string> $productIds
     *
     * @return array<string, string>|\stdClass product id to Y-m-d
     */
    public function lastInvoiced(Company $company, array $productIds): array|\stdClass
    {
        if ($productIds === []) {
            return new \stdClass();
        }
        $rows = $this->conn->fetchAllKeyValue(
            'SELECT il.product_id, MAX(i.issue_date) FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id
             WHERE il.product_id IN (:ids) AND i.company_id = :c AND ' . InsightsAggregator::eligibleSql() . ' GROUP BY il.product_id',
            ['ids' => $productIds, 'c' => $company->getId()->toRfc4122()],
            ['ids' => ArrayParameterType::STRING],
        );

        return $rows === [] ? new \stdClass() : array_map(static fn ($date): string => substr((string) $date, 0, 10), $rows);
    }

    /**
     * One direction of the product: totals, twelve months, the partners behind them.
     *
     * @param list<array<string, mixed>>                $monthly
     * @param list<array<string, mixed>>                $parties
     * @param list<array<string, mixed>>                $units
     * @param array<string, mixed>|null                 $allTime
     * @param array{currency: string, format: \Closure} $money
     *
     * @return array<string, mixed>
     */
    private function side(array $monthly, array $parties, array $units, ?array $allTime, \DateTimeImmutable $from, array $money): array
    {
        $byMonth = array_column($monthly, null, 'month');
        $months = [];
        $net = 0.0;
        $invoiceCount = 0;
        for ($i = 0, $month = $from; $i < self::MONTHS; $i++, $month = $month->modify('+1 month')) {
            $row = $byMonth[$month->format('Y-m')] ?? null;
            $net += (float) ($row['net'] ?? 0);
            $invoiceCount += (int) ($row['invoices'] ?? 0);
            $months[] = ['month' => $month->format('Y-m'), 'net' => $money['format']($row['net'] ?? 0), 'invoiceCount' => (int) ($row['invoices'] ?? 0)];
        }

        // Quantities add up only inside one unit, so each unit keeps its own total.
        $quantities = [];
        foreach ($units as $row) {
            $unit = (string) $row['unit'];
            $quantities[$unit] = ($quantities[$unit] ?? 0.0) + (float) $row['quantity'];
        }
        arsort($quantities);

        // An average price means something only when every line shares the unit and the currency.
        $average = null;
        if (count($units) === 1 && (float) $units[0]['quantity'] > 0) {
            $average = [
                'amount' => number_format((float) $units[0]['net'] / (float) $units[0]['quantity'], 2, '.', ''),
                'currency' => $units[0]['currency'],
                'unit' => $units[0]['unit'],
            ];
        }

        $top = array_slice($parties, 0, self::TOP_PARTIES);
        $rest = array_slice($parties, self::TOP_PARTIES);

        return [
            'net' => $money['format']($net),
            'invoiceCount' => $invoiceCount,
            'partyCount' => count($parties),
            'quantities' => array_map(
                static fn (string $unit, float $quantity): array => ['unit' => $unit, 'quantity' => round($quantity, 4)],
                array_keys($quantities),
                array_values($quantities),
            ),
            'averageUnitPrice' => $average,
            'lastInvoiceDate' => $allTime && $allTime['last_date'] ? substr((string) $allTime['last_date'], 0, 10) : null,
            'allTimeInvoiceCount' => (int) ($allTime['invoices'] ?? 0),
            'monthly' => $months,
            'parties' => array_map(static fn (array $row): array => [
                'id' => $row['party_id'],
                'name' => $row['party_name'],
                'net' => $money['format']($row['net']),
                'quantity' => round((float) $row['quantity'], 4),
                'invoiceCount' => (int) $row['invoices'],
                'share' => $net > 0 ? round((float) $row['net'] / $net * 100, 1) : null,
            ], $top),
            'otherParties' => [
                'count' => count($rest),
                'net' => $money['format'](array_sum(array_map('floatval', array_column($rest, 'net')))),
            ],
        ];
    }

    private function where(): string
    {
        return "il.product_id = :p AND i.company_id = :c AND i.direction IN ('outgoing', 'incoming') AND " . InsightsAggregator::eligibleSql();
    }

    /** RON value of one unit of the invoice currency: the invoice's own rate, else today's BNR rate. */
    private function rateSql(): string
    {
        $fallback = $this->exchangeRates->buildFallbackRateSqlForCurrencies(InsightsAggregator::FALLBACK_CURRENCIES, 'i.currency');

        return "(CASE WHEN i.currency = 'RON' THEN 1 ELSE COALESCE(i.exchange_rate, $fallback) END)";
    }

    /**
     * Sums are built in RON. A company that reports in another currency gets them converted at
     * today's BNR rate, the same way the other insights do.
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
