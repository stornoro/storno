<?php

declare(strict_types=1);

namespace App\Service\Insights;

use App\Entity\Company;
use App\Service\Cache\CompanyStatsCache;
use App\Service\ExchangeRateService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The figures of the client and supplier lists: what is owed and overdue, what was invoiced in
 * the last twelve months, and how many partners fall under each quick filter.
 *
 * Invoices count the way the insights count them: eligibleSql(), matched to the partner by
 * client_id or supplier_id. Open and overdue amounts include VAT and stay in their own currency,
 * because that is what gets paid. Twelve-month amounts come from party_month_stats, net of VAT,
 * in the company's currency. The window is the insights window: this month, which is not over
 * yet, and the eleven before it.
 *
 * The predicates used by the list filters live here too, so a chip count and the rows behind it
 * are always computed the same way.
 */
final class PartyListSummaryService
{
    public const CLIENT = InsightsAggregator::CLIENT;
    public const SUPPLIER = InsightsAggregator::SUPPLIER;
    private const MONTHS = 12;
    /** Same lifetime as the other list aggregates: until the company's next write, at most this. */
    private const CACHE_TTL = 600;

    public function __construct(
        private readonly Connection $conn,
        private readonly ExchangeRateService $exchangeRates,
        private readonly CompanyStatsCache $statsCache,
    ) {
    }

    // ── Predicates shared with the repositories ─────────────────────────

    /** First day of the oldest month of the twelve-month window, Y-m-d. */
    public static function windowStart(?\DateTimeImmutable $today = null): string
    {
        $today ??= new \DateTimeImmutable('today');

        return $today->modify('first day of this month')->modify('-' . (self::MONTHS - 1) . ' months')->format('Y-m-d');
    }

    /**
     * Net and invoice count of each partner over the twelve-month window, the figures rows() puts
     * on a list row. For a join that orders the list by them. Needs :companyId and the
     * parameters of windowStatsParams().
     */
    public static function windowStatsSql(string $type): string
    {
        return "SELECT party_id, SUM(net_ron) AS net, SUM(invoice_count) AS invoices
                FROM party_month_stats
                WHERE company_id = :companyId AND party_type = '" . ($type === self::SUPPLIER ? self::SUPPLIER : self::CLIENT) . "'
                  AND month >= :windowFrom AND month <= :windowTo
                GROUP BY party_id";
    }

    /** @return array{windowFrom: string, windowTo: string} */
    public static function windowStatsParams(?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');

        return ['windowFrom' => self::windowStart($today), 'windowTo' => $today->modify('first day of this month')->format('Y-m-d')];
    }

    /**
     * True for a partner with at least one open invoice, or one past its due date when $overdue.
     * Written as a scalar subquery with LIMIT 1 so it stays one index probe per partner on
     * (client_id|supplier_id, paid_at, due_date). Needs the :companyId parameter, and :today
     * when $overdue.
     */
    public static function openSql(string $type, string $partyAlias, bool $overdue = false): string
    {
        [$column, $direction] = self::columns($type);
        $due = $overdue ? ' AND oi.due_date < :today' : '';

        return "(SELECT 1 FROM invoice oi
            WHERE oi.$column = $partyAlias.id AND oi.paid_at IS NULL$due AND oi.company_id = :companyId
              AND oi.direction = '$direction' AND (oi.total - oi.amount_paid) > 0 AND " . InsightsAggregator::eligibleSql('oi') . '
            LIMIT 1) IS NOT NULL';
    }

    /** True for a partner without an invoice in the twelve-month window. Needs :companyId and :windowStart. */
    public static function noRecentInvoicesSql(string $type, string $partyAlias): string
    {
        return "(SELECT 1 FROM party_month_stats pm
            WHERE pm.company_id = :companyId AND pm.party_type = '$type' AND pm.party_id = $partyAlias.id
              AND pm.month >= :windowStart AND pm.invoice_count > 0
            LIMIT 1) IS NULL";
    }

    /** True for a client with at least one active recurring invoice. Needs :companyId. */
    public static function activeRecurringSql(string $clientAlias): string
    {
        return "(SELECT 1 FROM recurring_invoice ri
            WHERE ri.client_id = $clientAlias.id AND ri.company_id = :companyId AND ri.is_active = 1 AND ri.deleted_at IS NULL
            LIMIT 1) IS NOT NULL";
    }

    /**
     * Open balance of each partner in RON, for ordering only: it adds currencies together at the
     * invoice's own rate (else today's BNR rate), which is fine to rank partners but is never shown.
     * A derived table to LEFT JOIN on "<alias>.party_id"; needs :companyId.
     */
    public function openBalanceRonJoin(string $type, string $alias): string
    {
        [$column, $direction] = self::columns($type);
        $rate = $this->rateSql('ob');

        return "LEFT JOIN (
            SELECT ob.$column AS party_id, SUM((ob.total - ob.amount_paid) * $rate) AS open_ron
            FROM invoice ob
            WHERE ob.company_id = :companyId AND ob.direction = '$direction' AND ob.$column IS NOT NULL
              AND ob.paid_at IS NULL AND (ob.total - ob.amount_paid) > 0 AND " . InsightsAggregator::eligibleSql('ob') . "
            GROUP BY ob.$column
        ) $alias";
    }

    // ── Company-wide figures ────────────────────────────────────────────

    /**
     * The three figures on top of the list. Only invoices of partners that are still in the list
     * (linked and not deleted) count, so the figures add up to the rows below them. The net of the
     * last twelve months is the company's, the same figure the insights show.
     *
     * @return array<string, mixed>
     */
    public function summary(Company $company, string $type, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $companyId = $company->getId()->toRfc4122();

        return $this->statsCache->get($companyId, "party-list.summary|$type|" . $today->format('Y-m-d'), function () use ($company, $companyId, $type, $today): array {
            [$column, $direction, $table] = self::columns($type);
            $day = $today->format('Y-m-d');
            $from = self::windowStart($today);
            $to = $today->modify('first day of this month')->format('Y-m-d');
            $money = $this->money($company);

            $open = $this->conn->fetchAllAssociative(
                "SELECT i.currency,
                        SUM(i.total - i.amount_paid) AS total,
                        SUM(CASE WHEN i.due_date < :today THEN i.total - i.amount_paid ELSE 0 END) AS overdue,
                        COUNT(DISTINCT i.$column) AS partners,
                        COUNT(DISTINCT CASE WHEN i.due_date < :today THEN i.$column END) AS overdue_partners,
                        MIN(CASE WHEN i.due_date < :today THEN i.due_date END) AS oldest_overdue
                 FROM invoice i JOIN $table p ON p.id = i.$column AND p.deleted_at IS NULL
                 WHERE i.company_id = :c AND i.direction = :d AND i.paid_at IS NULL AND (i.total - i.amount_paid) > 0 AND " . InsightsAggregator::eligibleSql() . '
                 GROUP BY i.currency ORDER BY total DESC',
                ['c' => $companyId, 'd' => $direction, 'today' => $day],
            );
            // Partners across currencies: one owed in RON and EUR is one partner.
            $partners = $this->conn->fetchAssociative(
                "SELECT COUNT(DISTINCT i.$column) AS open_partners,
                        COUNT(DISTINCT CASE WHEN i.due_date < :today THEN i.$column END) AS overdue_partners
                 FROM invoice i JOIN $table p ON p.id = i.$column AND p.deleted_at IS NULL
                 WHERE i.company_id = :c AND i.direction = :d AND i.paid_at IS NULL AND (i.total - i.amount_paid) > 0 AND " . InsightsAggregator::eligibleSql(),
                ['c' => $companyId, 'd' => $direction, 'today' => $day],
            ) ?: [];
            $net = $this->conn->fetchOne(
                'SELECT COALESCE(SUM(net_ron), 0) FROM party_month_stats WHERE company_id = :c AND party_type = :t AND party_id = :all AND month >= :from AND month <= :to',
                ['c' => $companyId, 't' => $type, 'all' => InsightsAggregator::ALL_PARTIES, 'from' => $from, 'to' => $to],
            );

            $oldest = array_filter(array_column($open, 'oldest_overdue'));

            return [
                'asOf' => $day,
                'currency' => $money['currency'],
                'period' => ['from' => $from, 'to' => $to],
                'open' => array_map(static fn (array $r): array => [
                    'currency' => $r['currency'],
                    'total' => self::amount($r['total']),
                    'overdue' => self::amount($r['overdue']),
                    'partners' => (int) $r['partners'],
                    'overduePartners' => (int) $r['overdue_partners'],
                    'oldestOverdueDate' => $r['oldest_overdue'] ? substr((string) $r['oldest_overdue'], 0, 10) : null,
                ], $open),
                'openPartners' => (int) ($partners['open_partners'] ?? 0),
                'overduePartners' => (int) ($partners['overdue_partners'] ?? 0),
                'oldestOverdueDate' => $oldest === [] ? null : substr((string) min($oldest), 0, 10),
                'net' => $money['format']($net ?: 0),
                'invoicedPartners' => $this->invoicedPartners($companyId, $type, $from, $to),
            ];
        }, self::CACHE_TTL);
    }

    /**
     * How many partners fall under each quick filter of the list, company-wide.
     *
     * @return array<string, int>
     */
    public function counts(Company $company, string $type, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $companyId = $company->getId()->toRfc4122();

        return $this->statsCache->get($companyId, "party-list.counts|$type|" . $today->format('Y-m-d'), function () use ($companyId, $type, $today): array {
            $table = self::columns($type)[2];
            $alias = 'p';
            $extra = $type === self::SUPPLIER
                ? 'COALESCE(SUM(p.inactive = 1), 0) AS inactive, COALESCE(SUM(p.is_vat_payer = 0), 0) AS non_vat_payer'
                : 'COALESCE(SUM(p.overdue_reminders_disabled = 1), 0) AS reminders_disabled, COALESCE(SUM(' . self::activeRecurringSql($alias) . '), 0) AS recurring';

            $row = $this->conn->fetchAssociative(
                'SELECT COUNT(*) AS total,
                        COALESCE(SUM(' . self::openSql($type, $alias) . '), 0) AS unpaid,
                        COALESCE(SUM(' . self::openSql($type, $alias, true) . "), 0) AS overdue,
                        $extra
                 FROM $table p WHERE p.company_id = :companyId AND p.deleted_at IS NULL",
                ['companyId' => $companyId, 'today' => $today->format('Y-m-d')],
            ) ?: [];
            $all = (int) ($row['total'] ?? 0);
            $invoiced = $this->invoicedPartners($companyId, $type, self::windowStart($today), $today->modify('first day of this month')->format('Y-m-d'));

            $counts = [
                'all' => $all,
                'unpaid' => (int) ($row['unpaid'] ?? 0),
                'overdue' => (int) ($row['overdue'] ?? 0),
            ];
            if ($type === self::SUPPLIER) {
                $counts['inactive'] = (int) ($row['inactive'] ?? 0);
                $counts['nonVatPayer'] = (int) ($row['non_vat_payer'] ?? 0);
            } else {
                $counts['remindersDisabled'] = (int) ($row['reminders_disabled'] ?? 0);
                $counts['recurring'] = (int) ($row['recurring'] ?? 0);
            }
            $counts['noRecentInvoices'] = max(0, $all - $invoiced);

            return $counts;
        }, self::CACHE_TTL);
    }

    // ── One page of the list ────────────────────────────────────────────

    /**
     * The figures of each partner on one page of the list, keyed by partner id. A fixed number of
     * queries for the whole page, whatever its size. Every id given gets an entry.
     *
     * @param list<string> $partyIds
     *
     * @return array<string, array<string, mixed>>|\stdClass
     */
    public function rows(Company $company, string $type, array $partyIds, ?\DateTimeImmutable $today = null): array|\stdClass
    {
        if ($partyIds === []) {
            return new \stdClass();
        }
        $today ??= new \DateTimeImmutable('today');
        [$column, $direction, $table] = self::columns($type);
        $companyId = $company->getId()->toRfc4122();
        $day = $today->format('Y-m-d');
        $money = $this->money($company);
        $ids = ['ids' => ArrayParameterType::STRING];

        $stats = $this->conn->fetchAllAssociativeIndexed(
            'SELECT party_id, SUM(net_ron) AS net, SUM(invoice_count) AS invoices, SUM(late_days_sum) AS late_days, SUM(late_count) AS late_count
             FROM party_month_stats
             WHERE company_id = :c AND party_type = :t AND party_id IN (:ids) AND month >= :from AND month <= :to
             GROUP BY party_id',
            ['c' => $companyId, 't' => $type, 'ids' => $partyIds, 'from' => self::windowStart($today), 'to' => $today->modify('first day of this month')->format('Y-m-d')],
            $ids,
        );

        $open = $this->conn->fetchAllAssociative(
            "SELECT i.$column AS party_id, i.currency,
                    COUNT(*) AS open_count,
                    SUM(i.total - i.amount_paid) AS total,
                    SUM(CASE WHEN i.due_date < :today THEN i.total - i.amount_paid ELSE 0 END) AS overdue,
                    SUM(CASE WHEN i.due_date < :today THEN 1 ELSE 0 END) AS overdue_count,
                    MIN(CASE WHEN i.due_date < :today THEN i.due_date END) AS oldest_overdue,
                    MIN(CASE WHEN i.due_date >= :today THEN i.due_date END) AS next_due
             FROM invoice i
             WHERE i.$column IN (:ids) AND i.paid_at IS NULL AND i.company_id = :c AND i.direction = :d AND (i.total - i.amount_paid) > 0 AND " . InsightsAggregator::eligibleSql() . "
             GROUP BY i.$column, i.currency
             ORDER BY total DESC",
            ['ids' => $partyIds, 'c' => $companyId, 'd' => $direction, 'today' => $day],
            $ids,
        );
        $openBy = [];
        foreach ($open as $r) {
            $openBy[$r['party_id']][] = [
                'currency' => $r['currency'],
                'total' => self::amount($r['total']),
                'overdue' => self::amount($r['overdue']),
                'openCount' => (int) $r['open_count'],
                'overdueCount' => (int) $r['overdue_count'],
                'oldestOverdueDate' => $r['oldest_overdue'] ? substr((string) $r['oldest_overdue'], 0, 10) : null,
                'nextDueDate' => $r['next_due'] ? substr((string) $r['next_due'], 0, 10) : null,
            ];
        }

        // Read off the end of the (company_id, partner, issue_date) index for each partner of the
        // page. MAX() with the eligibility filters would read every invoice of a busy partner.
        $last = $this->conn->fetchAllKeyValue(
            "SELECT p.id, (SELECT i.issue_date FROM invoice i
                    WHERE i.company_id = :c AND i.$column = p.id AND i.direction = :d AND " . InsightsAggregator::eligibleSql() . "
                    ORDER BY i.issue_date DESC LIMIT 1)
             FROM $table p WHERE p.id IN (:ids)",
            ['ids' => $partyIds, 'c' => $companyId, 'd' => $direction],
            $ids,
        );

        $recurring = [];
        if ($type === self::CLIENT) {
            $recurring = array_fill_keys($this->conn->fetchFirstColumn(
                'SELECT DISTINCT ri.client_id FROM recurring_invoice ri
                 WHERE ri.client_id IN (:ids) AND ri.company_id = :c AND ri.is_active = 1 AND ri.deleted_at IS NULL',
                ['ids' => $partyIds, 'c' => $companyId],
                $ids,
            ), true);
        }

        $rows = [];
        foreach ($partyIds as $id) {
            $s = $stats[$id] ?? null;
            $row = [
                'net' => $money['format']($s['net'] ?? 0),
                'invoiceCount' => (int) ($s['invoices'] ?? 0),
                'open' => $openBy[$id] ?? [],
                'lastInvoiceDate' => !empty($last[$id]) ? substr((string) $last[$id], 0, 10) : null,
            ];
            if ($type === self::CLIENT) {
                $paidCount = (int) ($s['late_count'] ?? 0);
                $row['payment'] = [
                    'avgDaysLate' => $paidCount >= InsightsService::MIN_PAID_INVOICES ? round((int) $s['late_days'] / $paidCount, 1) : null,
                    'paidCount' => $paidCount,
                    'minimum' => InsightsService::MIN_PAID_INVOICES,
                ];
                $row['hasActiveRecurring'] = isset($recurring[$id]);
            }
            $rows[$id] = $row;
        }

        return $rows;
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string, 2: string} partner column of invoice, invoice direction, partner table */
    private static function columns(string $type): array
    {
        return match ($type) {
            self::CLIENT => ['client_id', 'outgoing', 'client'],
            self::SUPPLIER => ['supplier_id', 'incoming', 'supplier'],
            default => throw new \InvalidArgumentException("Unknown partner type $type."),
        };
    }

    /** Partners still in the list with at least one invoice in the window. */
    private function invoicedPartners(string $companyId, string $type, string $from, string $to): int
    {
        $table = self::columns($type)[2];

        return (int) $this->conn->fetchOne(
            "SELECT COUNT(DISTINCT pm.party_id) FROM party_month_stats pm
             JOIN $table p ON p.id = pm.party_id AND p.deleted_at IS NULL
             WHERE pm.company_id = :c AND pm.party_type = :t AND pm.month >= :from AND pm.month <= :to AND pm.invoice_count > 0",
            ['c' => $companyId, 't' => $type, 'from' => $from, 'to' => $to],
        );
    }

    private static function amount(float|int|string|null $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** RON value of one unit of the invoice currency: the invoice's own rate, else today's BNR rate. */
    private function rateSql(string $alias): string
    {
        $fallback = $this->exchangeRates->buildFallbackRateSqlForCurrencies(InsightsAggregator::FALLBACK_CURRENCIES, "$alias.currency");

        return "(CASE WHEN $alias.currency = 'RON' THEN 1 ELSE COALESCE($alias.exchange_rate, $fallback) END)";
    }

    /**
     * The summary table holds RON. A company that reports in another currency gets the amounts
     * converted at today's BNR rate, the same way the insights do.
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
