<?php

namespace App\Repository;

use App\Util\SearchTerms;
use App\Entity\Company;
use App\Entity\Supplier;
use App\Service\Cache\CompanyStatsCache;
use App\Service\ExchangeRateService;
use App\Service\Insights\InsightsAggregator;
use App\Service\Insights\PartyListSummaryService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Supplier>
 */
class SupplierRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ExchangeRateService $exchangeRateService,
        private readonly CompanyStatsCache $statsCache,
        private readonly PartyListSummaryService $partyListSummary,
    ) {
        parent::__construct($registry, Supplier::class);
    }

    /**
     * @return Supplier[]
     */
    public function findAllByCompany(Company $company): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.company = :company')
            ->andWhere('s.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->orderBy('s.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByCif(Company $company, string $cif): ?Supplier
    {
        return $this->createQueryBuilder('s')
            ->where('s.company = :company')
            ->andWhere('s.cif = :cif')
            ->andWhere('s.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('cif', $cif)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByCompanyPaginated(Company $company, array $filters = [], int $page = 1, int $limit = 20): array
    {
        $qb = $this->createQueryBuilder('s')
            ->where('s.company = :company')
            ->andWhere('s.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->orderBy('s.createdAt', 'DESC');

        if (isset($filters['search']) && is_string($filters['search'])) {
            SearchTerms::applyTo($qb, $filters['search'], ['s.name', 's.cif', 's.vatCode', 's.email', 's.registrationNumber']);
        }

        $qb->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit);

        $paginator = new Paginator($qb);

        return [
            'data' => iterator_to_array($paginator),
            'total' => count($paginator),
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /** Allowed sort keys → SQL ORDER BY fragments. The trailing id breaks ties so pages never overlap. */
    private const SORT_MAP = [
        'recent'         => 's.created_at DESC, s.id DESC',
        // The three below order by the figures of the list row (PartyListSummaryService::rows):
        // net and invoice count of the last 12 months, and the last invoice that counts.
        'mostInvoiced'   => 'COALESCE(w.net, 0) DESC, s.created_at DESC, s.id DESC',
        'mostInvoices'   => 'COALESCE(w.invoices, 0) DESC, s.created_at DESC, s.id DESC',
        'recentActivity' => 'inv.last_eligible_date DESC, s.created_at DESC, s.id DESC',
        'name'           => 's.name ASC, s.id ASC',
        // Open balance in RON, for ordering only (PartyListSummaryService::openBalanceRonJoin).
        'openBalance'    => 'COALESCE(ob.open_ron, 0) DESC, s.name ASC, s.id ASC',
    ];

    /**
     * Whole-company aggregates live until the company's next write moves the cache version; the
     * TTL only bounds writes that bypass the ORM.
     */
    private const STATS_TTL = 600;

    /** Sort keys that order by an invoice statistic, so the page can only be cut after aggregating. */
    private const STAT_SORTS = ['mostInvoiced', 'mostInvoices', 'recentActivity'];

    private const SUPPLIER_COLUMNS = '
        s.id, s.name, s.cif, s.vat_code AS vatCode, s.is_vat_payer AS isVatPayer,
        s.address, s.city, s.county, s.email, s.phone, s.last_synced_at AS lastSyncedAt, s.source,
        s.affiliated, s.inactive, s.vat_registered AS vatRegistered, s.vat_on_collection AS vatOnCollection,
        s.efactura_registered AS efacturaRegistered, s.vies_valid AS viesValid, s.vat_status_checked_at AS vatStatusCheckedAt,
        s.created_at AS createdAt';

    /**
     * The quick filters of the list page (hasOpenBalance, hasOverdue, noRecentInvoices) use the
     * predicates of PartyListSummaryService, so they agree with its chip counts. The lifetime
     * invoiceCount, invoiceTotal and lastInvoiceDate keep their own older rules: every invoice
     * not deleted, matched by CIF.
     *
     * @param array{search?: ?string, sort?: ?string, vatPayer?: ?string, hasInvoices?: ?string, source?: ?string, hasOpenBalance?: bool, hasOverdue?: bool, noRecentInvoices?: bool, anafInactive?: bool} $filters
     *
     * @return array{data: array<array<string, mixed>>, total: int, hasForeignCurrencies: bool}
     */
    public function findByCompanyGrouped(Company $company, int $page = 1, int $limit = 20, ?string $search = null, array $filters = []): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $companyId = $company->getId()->toRfc4122();
        $defaultCurrency = $company->getDefaultCurrency() ?? 'RON';
        $defaultRate = $this->exchangeRateService->getRate($defaultCurrency) ?? 1.0;
        $fallbackRateSql = $this->exchangeRateService->buildFallbackRateSql($conn, $companyId, $defaultCurrency);

        // Defaults bound as named placeholders so user-controlled values can never
        // become part of the SQL fragment. Matches DashboardController / SalesAnalysisService.
        $convertTotalSql = "CASE WHEN currency = :defaultCurrency THEN total ELSE total * COALESCE(exchange_rate, $fallbackRateSql) / :defaultRate END";

        $clauses = [];
        $extraParams = [];
        $searchClause = SearchTerms::sqlClause($search, ['s.name', 's.cif', 's.vat_code', 's.email', 's.registration_number'], $extraParams);
        if ($searchClause !== null) {
            $clauses[] = $searchClause;
        }
        if (!empty($filters['vatPayer']) && in_array($filters['vatPayer'], ['yes', 'no'], true)) {
            $clauses[] = 's.is_vat_payer = :vatPayer';
            $extraParams['vatPayer'] = $filters['vatPayer'] === 'yes' ? 1 : 0;
        }
        if (!empty($filters['source']) && in_array($filters['source'], ['anaf_sync', 'manual'], true)) {
            $clauses[] = 's.source = :source';
            $extraParams['source'] = $filters['source'];
        }
        if (!empty($filters['anafInactive'])) {
            $clauses[] = 's.inactive = 1';
        }
        // "Has invoices" probes (invoice.company_id, invoice.sender_cif) once per supplier instead of
        // aggregating the totals. A scalar subquery with LIMIT 1 keeps it a per-row index probe:
        // MariaDB rewrites EXISTS into a semi-join that materializes every incoming invoice first.
        $filtersByInvoices = !empty($filters['hasInvoices']) && in_array($filters['hasInvoices'], ['active', 'dormant'], true);
        $hasInvoices = $filtersByInvoices ? $filters['hasInvoices'] : null;
        if ($filtersByInvoices) {
            $clauses[] = "(
                SELECT 1 FROM invoice hi
                WHERE hi.company_id = :companyId AND hi.sender_cif = s.cif AND hi.deleted_at IS NULL AND hi.direction = 'incoming'
                LIMIT 1
            ) IS " . ($hasInvoices === 'active' ? 'NOT NULL' : 'NULL');
        }
        if (!empty($filters['hasOpenBalance'])) {
            $clauses[] = PartyListSummaryService::openSql(PartyListSummaryService::SUPPLIER, 's');
            $filtersByInvoices = true;
        }
        if (!empty($filters['hasOverdue'])) {
            $clauses[] = PartyListSummaryService::openSql(PartyListSummaryService::SUPPLIER, 's', true);
            $extraParams['today'] = date('Y-m-d');
            $filtersByInvoices = true;
        }
        if (!empty($filters['noRecentInvoices'])) {
            $clauses[] = PartyListSummaryService::noRecentInvoicesSql(PartyListSummaryService::SUPPLIER, 's');
            $extraParams['windowStart'] = PartyListSummaryService::windowStart();
            $filtersByInvoices = true;
        }
        $whereExtra = $clauses ? ' AND ' . implode(' AND ', $clauses) : '';

        $sortKey = is_string($filters['sort'] ?? null) ? $filters['sort'] : 'recent';
        $orderBy = self::SORT_MAP[$sortKey] ?? self::SORT_MAP['recent'];

        $hasForeignCurrencies = $this->exchangeRateService->hasForeignCurrencies($conn, $companyId, $defaultCurrency, 'incoming');

        $offset = ($page - 1) * $limit;
        $pageTypes = [
            'pageLimit'  => ParameterType::INTEGER,
            'pageOffset' => ParameterType::INTEGER,
        ];
        $statParams = ['companyId' => $companyId, 'defaultCurrency' => $defaultCurrency, 'defaultRate' => $defaultRate];

        if (in_array($sortKey, self::STAT_SORTS, true)) {
            // Ordering by a statistic needs it for every supplier, so this path aggregates the
            // whole company. The result is cached until the company's next write.
            $cacheKey = 'suppliers.page|' . json_encode([$page, $limit, $extraParams, $hasInvoices, $sortKey, $defaultCurrency, $defaultRate, date('Y-m-d')]);
            $eligibleSql = InsightsAggregator::eligibleSql();
            $rows = $this->statsCache->get($companyId, $cacheKey, fn () => $conn->fetchAllAssociative(
                'SELECT ' . self::SUPPLIER_COLUMNS . ",
                    COALESCE(inv.invoice_count, 0) AS invoiceCount,
                    COALESCE(inv.invoice_total, 0) AS invoiceTotal,
                    inv.last_invoice_date AS lastInvoiceDate
                FROM supplier s
                LEFT JOIN (
                    SELECT sender_cif AS cif,
                           COUNT(*) AS invoice_count,
                           SUM($convertTotalSql) AS invoice_total,
                           MAX(issue_date) AS last_invoice_date,
                           MAX(CASE WHEN supplier_id IS NOT NULL AND $eligibleSql THEN issue_date END) AS last_eligible_date
                    FROM invoice i
                    WHERE company_id = :companyId AND deleted_at IS NULL AND direction = 'incoming'
                    GROUP BY sender_cif
                ) inv ON inv.cif = s.cif
                LEFT JOIN (" . PartyListSummaryService::windowStatsSql(PartyListSummaryService::SUPPLIER) . ") w ON w.party_id = s.id
                WHERE s.company_id = :companyId AND s.deleted_at IS NULL
                $whereExtra
                ORDER BY $orderBy
                LIMIT :pageLimit OFFSET :pageOffset",
                array_merge($statParams, PartyListSummaryService::windowStatsParams(), ['pageLimit' => $limit, 'pageOffset' => $offset], $extraParams),
                $pageTypes,
            ), self::STATS_TTL);
        } else {
            // Cut the page from the supplier table alone, then aggregate invoices only for its
            // CIFs through the (company_id, sender_cif) index. Ordering by the open balance joins
            // the open invoices of the whole company, so that page is cached like the stat sorts.
            $pageSql = 'SELECT ' . self::SUPPLIER_COLUMNS . '
                FROM supplier s
                ' . ($sortKey === 'openBalance' ? $this->partyListSummary->openBalanceRonJoin(PartyListSummaryService::SUPPLIER, 'ob') . ' ON ob.party_id = s.id' : '') . "
                WHERE s.company_id = :companyId AND s.deleted_at IS NULL
                $whereExtra
                ORDER BY $orderBy
                LIMIT :pageLimit OFFSET :pageOffset";
            $pageParams = array_merge(['companyId' => $companyId, 'pageLimit' => $limit, 'pageOffset' => $offset], $extraParams);
            $suppliers = $sortKey === 'openBalance'
                ? $this->statsCache->get($companyId, 'suppliers.page|' . json_encode([$page, $limit, $extraParams, $hasInvoices, $sortKey, date('Y-m-d')]), fn () => $conn->fetchAllAssociative($pageSql, $pageParams, $pageTypes), self::STATS_TTL)
                : $conn->fetchAllAssociative($pageSql, $pageParams, $pageTypes);

            $cifs = array_values(array_unique(array_filter(array_column($suppliers, 'cif'), static fn ($cif) => $cif !== null)));
            $stats = [];
            if ($cifs) {
                $statRows = $conn->fetchAllAssociative(
                    "SELECT sender_cif AS cif,
                            COUNT(*) AS invoice_count,
                            SUM($convertTotalSql) AS invoice_total,
                            MAX(issue_date) AS last_invoice_date
                     FROM invoice
                     WHERE company_id = :companyId AND sender_cif IN (:cifs) AND deleted_at IS NULL AND direction = 'incoming'
                     GROUP BY sender_cif",
                    array_merge($statParams, ['cifs' => $cifs]),
                    ['cifs' => ArrayParameterType::STRING],
                );
                foreach ($statRows as $statRow) {
                    $stats[self::cifKey($statRow['cif'])] = $statRow;
                }
            }

            // Same keys, in the same order, as the aggregated query above.
            $rows = [];
            foreach ($suppliers as $supplier) {
                $stat = $supplier['cif'] !== null ? ($stats[self::cifKey($supplier['cif'])] ?? null) : null;
                $supplier['invoiceCount'] = $stat['invoice_count'] ?? 0;
                $supplier['invoiceTotal'] = $stat['invoice_total'] ?? 0;
                $supplier['lastInvoiceDate'] = $stat['last_invoice_date'] ?? null;
                $rows[] = $supplier;
            }
        }

        foreach ($rows as &$row) {
            $row['isVatPayer'] = (bool) $row['isVatPayer'];
            $row['affiliated'] = (bool) $row['affiliated'];
            foreach (['inactive', 'vatRegistered', 'vatOnCollection', 'efacturaRegistered', 'viesValid'] as $flag) {
                $row[$flag] = $row[$flag] === null ? null : (bool) $row[$flag];
            }
            $row['invoiceCount'] = (int) $row['invoiceCount'];
            $row['invoiceTotal'] = round((float) $row['invoiceTotal'], 2);
        }
        unset($row);

        // Same WHERE chain as the page query so the total matches the filters.
        $countSql = "SELECT COUNT(*) FROM supplier s WHERE s.company_id = :companyId AND s.deleted_at IS NULL $whereExtra";
        $countParams = array_merge(['companyId' => $companyId], $extraParams);
        if ($filtersByInvoices) {
            // The filter probes the invoices of every supplier of the company, so its count is cached.
            $total = (int) $this->statsCache->get($companyId, 'suppliers.count|' . json_encode([$countParams, $hasInvoices]), fn () => $conn->fetchOne($countSql, $countParams), self::STATS_TTL);
        } else {
            $total = (int) $conn->fetchOne($countSql, $countParams);
        }

        return ['data' => $rows, 'total' => $total, 'hasForeignCurrencies' => $hasForeignCurrencies];
    }

    /** CIFs compare case- and trailing-space-insensitively in MySQL; the stats lookup must too. */
    private static function cifKey(string $cif): string
    {
        return mb_strtolower(rtrim($cif));
    }

    /**
     * Partners whose registry check is missing or older than `$since`: companies
     * with an identifier (CUI / VAT code), never individuals.
     *
     * @return Supplier[]
     */
    public function findStaleForVerification(Company $company, \DateTimeImmutable $since): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.company = :company')
            ->andWhere('s.deletedAt IS NULL')
            ->andWhere("(s.cif IS NOT NULL AND s.cif != '') OR (s.vatCode IS NOT NULL AND s.vatCode != '')")
            ->andWhere('s.vatStatusCheckedAt IS NULL OR s.vatStatusCheckedAt < :since')
            ->setParameter('company', $company)
            ->setParameter('since', $since)
            ->orderBy('s.vatStatusCheckedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
