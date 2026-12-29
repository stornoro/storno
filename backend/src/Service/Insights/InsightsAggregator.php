<?php

declare(strict_types=1);

namespace App\Service\Insights;

use App\Service\ExchangeRateService;
use App\Util\LineItemKey;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Keeps the summary tables behind the client, supplier, invoice and expenses insights:
 * party_month_stats, item_month_stats and line_item.
 *
 * A bucket is one partner type in one month of one company, optionally narrowed to some
 * partners. Refreshing a bucket rewrites its rows from the invoices, so it can be repeated at
 * any time and never drifts: there are no running totals to add to or subtract from.
 *
 * The readers (InsightsService) never touch the invoice table for totals, which is what keeps
 * a partner with tens of thousands of invoices as fast as one with ten.
 */
final class InsightsAggregator
{
    public const CLIENT = 'client';
    public const SUPPLIER = 'supplier';
    /** Rows for invoices with no linked partner, and for the whole company. */
    public const NO_PARTY = '-';
    public const ALL_PARTIES = '*';

    /** Above this many partners in one month it is cheaper to rewrite the month. */
    private const PARTY_LIST_LIMIT = 25;
    private const TAG_BATCH = 500;
    /** Currencies given a BNR rate when an invoice carries none of its own. */
    public const FALLBACK_CURRENCIES = ['EUR', 'USD', 'GBP', 'CHF', 'HUF', 'BGN', 'PLN', 'CZK', 'SEK', 'NOK', 'DKK', 'TRY', 'MDL', 'CAD', 'AUD', 'JPY'];

    private ?string $rateSql = null;

    public function __construct(
        private readonly Connection $conn,
        private readonly ExchangeRateService $exchangeRates,
    ) {
    }

    /** The invoices that count: issued or received for real, not drafts, cancellations or proformas. */
    public static function eligibleSql(string $alias = 'i'): string
    {
        return "$alias.deleted_at IS NULL AND $alias.status NOT IN ('draft', 'cancelled', 'rejected') AND $alias.document_type <> 'proforma'";
    }

    /**
     * @param list<array{type: string, partyId: ?string, month: string}> $buckets month as Y-m (or any date inside it)
     */
    public function refresh(string $companyId, array $buckets): void
    {
        $grouped = [];
        foreach ($buckets as $bucket) {
            if (!in_array($bucket['type'], [self::CLIENT, self::SUPPLIER], true)) {
                continue;
            }
            $month = self::monthStart($bucket['month']);
            $grouped[$bucket['type'] . '|' . $month][$bucket['partyId'] ?? self::NO_PARTY] = true;
        }

        foreach ($grouped as $key => $parties) {
            [$type, $month] = explode('|', $key);
            $partyIds = count($parties) > self::PARTY_LIST_LIMIT ? null : array_map('strval', array_keys($parties));
            $this->refreshMonth($companyId, $type, $month, $partyIds);
        }
    }

    /**
     * Rewrites one partner type in one month.
     *
     * @param list<string>|null $partyIds null for every partner of the month
     */
    public function refreshMonth(string $companyId, string $type, string $month, ?array $partyIds = null): void
    {
        $month = self::monthStart($month);
        $partyColumn = $type === self::SUPPLIER ? 'i.supplier_id' : 'i.client_id';
        $partyExpr = "COALESCE($partyColumn, '" . self::NO_PARTY . "')";

        $params = [
            'company' => $companyId,
            'direction' => $type === self::SUPPLIER ? 'incoming' : 'outgoing',
            'type' => $type,
            'month' => $month,
            'nextMonth' => (new \DateTimeImmutable($month))->modify('+1 month')->format('Y-m-d'),
        ];
        $types = [];
        $invoiceFilter = 'i.company_id = :company AND i.direction = :direction AND i.issue_date >= :month AND i.issue_date < :nextMonth';
        $rowFilter = 'company_id = :company AND party_type = :type AND month = :month';
        if ($partyIds !== null) {
            $params['parties'] = $partyIds;
            $types['parties'] = ArrayParameterType::STRING;
            // Compared on the column itself, so the partner index is used and refreshing one
            // partner does not read the whole month of the company.
            $invoiceFilter .= in_array(self::NO_PARTY, $partyIds, true)
                ? " AND ($partyColumn IN (:parties) OR $partyColumn IS NULL)"
                : " AND $partyColumn IN (:parties)";
            $rowFilter .= ' AND party_id IN (:parties)';
        }
        $eligible = $invoiceFilter . ' AND ' . self::eligibleSql();

        $this->tagLines($invoiceFilter, $params, $types, $companyId);

        $rate = $this->rateSql();
        $paidOn = 'COALESCE((SELECT MAX(p.payment_date) FROM payment p WHERE p.invoice_id = i.id), DATE(i.paid_at))';
        $settled = 'i.paid_at IS NOT NULL AND i.due_date IS NOT NULL AND i.total > 0';

        $this->conn->transactional(function () use ($params, $types, $rowFilter, $eligible, $partyExpr, $rate, $paidOn, $settled): void {
            $this->conn->executeStatement("DELETE FROM party_month_stats WHERE $rowFilter", $params, $types);
            $this->conn->executeStatement(
                "REPLACE INTO party_month_stats (company_id, party_type, party_id, month, invoice_count, net_ron, vat_ron, total_ron, late_days_sum, late_count, updated_at)
                 SELECT :company, :type, $partyExpr, :month, COUNT(*),
                        COALESCE(SUM(i.subtotal * $rate), 0), COALESCE(SUM(i.vat_total * $rate), 0), COALESCE(SUM(i.total * $rate), 0),
                        COALESCE(SUM(CASE WHEN $settled THEN DATEDIFF($paidOn, i.due_date) ELSE 0 END), 0),
                        COALESCE(SUM(CASE WHEN $settled THEN 1 ELSE 0 END), 0),
                        NOW()
                 FROM invoice i WHERE $eligible GROUP BY $partyExpr",
                $params,
                $types,
            );

            // The company row is the sum of the partner rows, so it never needs the invoices again.
            $own = ['company' => $params['company'], 'type' => $params['type'], 'month' => $params['month']];
            $this->conn->executeStatement("DELETE FROM party_month_stats WHERE company_id = :company AND party_type = :type AND month = :month AND party_id = '" . self::ALL_PARTIES . "'", $own);
            $this->conn->executeStatement(
                "REPLACE INTO party_month_stats (company_id, party_type, party_id, month, invoice_count, net_ron, vat_ron, total_ron, late_days_sum, late_count, updated_at)
                 SELECT :company, :type, '" . self::ALL_PARTIES . "', :month, SUM(invoice_count), SUM(net_ron), SUM(vat_ron), SUM(total_ron), SUM(late_days_sum), SUM(late_count), NOW()
                 FROM party_month_stats WHERE company_id = :company AND party_type = :type AND month = :month AND party_id <> '" . self::ALL_PARTIES . "'
                 HAVING COUNT(*) > 0",
                $own,
            );

            $this->conn->executeStatement("DELETE FROM item_month_stats WHERE $rowFilter", $params, $types);
            $this->conn->executeStatement(
                "REPLACE INTO item_month_stats (company_id, party_type, party_id, item_hash, month, currency, quantity, net, net_ron, line_count, invoice_count)
                 SELECT :company, :type, $partyExpr, il.item_hash, :month, i.currency,
                        COALESCE(SUM(il.quantity), 0), COALESCE(SUM(il.line_total), 0), COALESCE(SUM(il.line_total * $rate), 0),
                        COUNT(*), COUNT(DISTINCT i.id)
                 FROM invoice_line il INNER JOIN invoice i ON i.id = il.invoice_id
                 WHERE $eligible AND il.item_hash IS NOT NULL
                 GROUP BY $partyExpr, il.item_hash, i.currency",
                $params,
                $types,
            );
        });
    }

    /**
     * Gives an item to every line of the selected invoices that has none yet (lines written before
     * this feature, or by SQL that bypasses the ORM) and records the items that are new.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    private function tagLines(string $invoiceFilter, array $params, array $types, string $companyId): void
    {
        do {
            $rows = $this->conn->fetchAllAssociative(
                "SELECT il.id, il.description, il.unit_of_measure, i.company_id, i.direction, i.sender_cif, i.supplier_id
                 FROM invoice_line il INNER JOIN invoice i ON i.id = il.invoice_id
                 WHERE $invoiceFilter AND il.item_hash IS NULL LIMIT " . self::TAG_BATCH,
                $params,
                $types,
            );
            $this->tagRows($rows);
        } while (count($rows) === self::TAG_BATCH);

        $missing = $this->conn->fetchAllAssociative(
            "SELECT il.item_hash, MIN(il.description) AS description, MIN(il.unit_of_measure) AS unit, MIN(i.direction) AS direction, MIN(i.sender_cif) AS sender_cif, MIN(i.supplier_id) AS supplier_id
             FROM invoice_line il INNER JOIN invoice i ON i.id = il.invoice_id
             LEFT JOIN line_item li ON li.hash = il.item_hash
             WHERE $invoiceFilter AND il.item_hash IS NOT NULL AND li.hash IS NULL
             GROUP BY il.item_hash",
            $params,
            $types,
        );
        foreach ($missing as $row) {
            $this->conn->executeStatement(
                'INSERT IGNORE INTO line_item (hash, company_id, scope, unit, name, created_at) VALUES (:hash, :company, :scope, :unit, :name, NOW())',
                [
                    'hash' => $row['item_hash'],
                    'company' => $companyId,
                    'scope' => mb_substr(LineItemKey::scope($row['direction'], $row['sender_cif'], $row['supplier_id']), 0, 60),
                    'unit' => mb_substr((string) $row['unit'], 0, 20),
                    'name' => LineItemKey::parse($row['description'])['name'],
                ],
            );
        }
    }

    /**
     * Writes item_hash and the billed period on lines read as rows. Shared with the rebuild command.
     *
     * @param list<array{id: string, company_id: string, description: ?string, unit_of_measure: ?string, direction: ?string, sender_cif: ?string, supplier_id: ?string}> $rows
     */
    public function tagRows(array $rows): void
    {
        foreach ($rows as $row) {
            $parsed = LineItemKey::parse($row['description']);
            $hash = LineItemKey::hash($row['company_id'], LineItemKey::scope($row['direction'], $row['sender_cif'], $row['supplier_id']), $row['unit_of_measure'], $parsed['key']);
            $this->conn->executeStatement(
                'UPDATE invoice_line SET item_hash = :hash, period_from = :from, period_to = :to WHERE id = :id',
                ['hash' => $hash, 'from' => $parsed['periodFrom']?->format('Y-m-d'), 'to' => $parsed['periodTo']?->format('Y-m-d'), 'id' => $row['id']],
            );
        }
    }

    /**
     * Rewrites every summary row of one company from its invoices, for invoices written with
     * plain SQL that the listener never saw (a backup restore). Lines without an item get one
     * first; the rest is the same work as app:insights:rebuild --company, without the progress.
     */
    public function rebuildCompany(string $companyId): void
    {
        $after = '';
        while (true) {
            $invoices = $this->conn->fetchAllAssociativeIndexed(
                'SELECT i.id, i.company_id, i.direction, i.sender_cif, i.supplier_id FROM invoice i
                 WHERE i.company_id = :company AND i.id > :after ORDER BY i.id LIMIT ' . self::TAG_BATCH,
                ['company' => $companyId, 'after' => $after],
            );
            if ($invoices === []) {
                break;
            }
            $lines = $this->conn->fetchAllAssociative(
                'SELECT il.id, il.invoice_id, il.description, il.unit_of_measure FROM invoice_line il WHERE il.invoice_id IN (:ids) AND il.item_hash IS NULL',
                ['ids' => array_map('strval', array_keys($invoices))],
                ['ids' => ArrayParameterType::STRING],
            );
            $rows = array_map(static fn (array $line): array => $line + $invoices[$line['invoice_id']], $lines);
            if ($rows !== []) {
                $this->conn->transactional(fn () => $this->tagRows($rows));
            }
            $after = (string) array_key_last($invoices);
        }

        $this->purge($companyId);

        $buckets = $this->conn->fetchAllAssociative(
            "SELECT i.direction, DATE_FORMAT(i.issue_date, '%Y-%m-01') AS month FROM invoice i
             WHERE i.company_id = :company AND i.direction IS NOT NULL AND i.issue_date IS NOT NULL
             GROUP BY i.direction, DATE_FORMAT(i.issue_date, '%Y-%m-01')",
            ['company' => $companyId],
        );
        foreach ($buckets as $bucket) {
            $type = $bucket['direction'] === 'incoming' ? self::SUPPLIER : self::CLIENT;
            $this->refreshMonth($companyId, $type, $bucket['month']);
        }
    }

    /** Removes every summary row of a company (company deletion, or before a rebuild from scratch). */
    public function purge(string $companyId): void
    {
        foreach (['party_month_stats', 'item_month_stats', 'line_item'] as $table) {
            $this->conn->executeStatement("DELETE FROM $table WHERE company_id = :company", ['company' => $companyId]);
        }
    }

    public static function monthStart(string $date): string
    {
        return (new \DateTimeImmutable(strlen($date) === 7 ? $date . '-01' : $date))->format('Y-m-01');
    }

    /** RON value of one unit of the invoice currency: the invoice's own rate, else today's BNR rate. */
    private function rateSql(): string
    {
        if ($this->rateSql === null) {
            $fallback = $this->exchangeRates->buildFallbackRateSqlForCurrencies(self::FALLBACK_CURRENCIES, 'i.currency');
            $this->rateSql = "(CASE WHEN i.currency = 'RON' THEN 1 ELSE COALESCE(i.exchange_rate, $fallback) END)";
        }

        return $this->rateSql;
    }
}
