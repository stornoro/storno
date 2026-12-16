<?php

namespace App\Repository;

use App\Util\SearchTerms;
use App\Entity\Company;
use App\Entity\ProformaInvoice;
use App\Enum\ProformaStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProformaInvoice>
 */
class ProformaInvoiceRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, ProformaInvoice::class);
    }

    public function findWithDetails(string $uuid): ?ProformaInvoice
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.client', 'c')->addSelect('c')
            ->leftJoin('p.company', 'co')->addSelect('co')
            ->leftJoin('p.lines', 'pl')->addSelect('pl')
            ->leftJoin('p.convertedInvoice', 'ci')->addSelect('ci')
            ->where('p.id = :id')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('id', $uuid)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return ProformaInvoice[]
     */
    public function findExpired(): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.validUntil < :today')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('today', new \DateTime('today'))
            ->setParameter('statuses', [ProformaStatus::SENT, ProformaStatus::ACCEPTED])
            ->getQuery()
            ->getResult();
    }

    /**
     * @return ProformaInvoice[]
     */
    public function findExpiringSoon(int $days): array
    {
        $targetDate = new \DateTime("+{$days} days");

        return $this->createQueryBuilder('p')
            ->where('p.validUntil = :targetDate')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('targetDate', $targetDate->format('Y-m-d'))
            ->setParameter('statuses', [ProformaStatus::SENT, ProformaStatus::ACCEPTED])
            ->getQuery()
            ->getResult();
    }

    private const SORTABLE_COLUMNS = ['number', 'issueDate', 'total', 'status', 'createdAt', 'validUntil'];

    public function findByCompanyPaginated(Company $company, array $filters = [], int $page = 1, int $limit = 20): array
    {
        $sortField = 'createdAt';
        $sortOrder = 'DESC';

        if (isset($filters['sort']) && in_array($filters['sort'], self::SORTABLE_COLUMNS, true)) {
            $sortField = $filters['sort'];
        }
        if (isset($filters['order']) && in_array(strtoupper($filters['order']), ['ASC', 'DESC'], true)) {
            $sortOrder = strtoupper($filters['order']);
        }

        $currency = $filters['currency'] ?? $company->getDefaultCurrency() ?? 'RON';

        // The converted invoice is joined so each row can show its number without one query per row.
        // The id comes last in the order so rows with the same sort value keep their place between pages.
        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.client', 'c')->addSelect('c')
            ->leftJoin('p.convertedInvoice', 'ci')->addSelect('ci')
            ->where('p.company = :company')
            ->andWhere('p.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->orderBy('p.' . $sortField, $sortOrder)
            ->addOrderBy('p.id', $sortOrder);

        $this->applyFilters($qb, $filters);

        $qb->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit);

        $paginator = new Paginator($qb);

        // Aggregated totals (same currency, no conversion)
        $totalsQb = $this->createQueryBuilder('t')
            ->select(
                'COALESCE(SUM(t.subtotal), 0) AS totalExcluding',
                'COALESCE(SUM(t.vatTotal), 0) AS totalVat',
                'COALESCE(SUM(t.total), 0) AS totalIncluding',
            )
            ->leftJoin('t.client', 'c')
            ->where('t.company = :company')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $company);

        $this->applyFilters($totalsQb, $filters);

        $totals = $totalsQb->getQuery()->getSingleResult();

        // Distinct currencies for this company
        $distinctCurrencies = $this->createQueryBuilder('dc')
            ->select('DISTINCT dc.currency')
            ->where('dc.company = :company')
            ->andWhere('dc.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->getQuery()
            ->getSingleColumnResult();

        return [
            'data' => iterator_to_array($paginator),
            'total' => count($paginator),
            'page' => $page,
            'limit' => $limit,
            'currency' => $currency,
            'distinctCurrencies' => $distinctCurrencies,
            'totals' => [
                'subtotal' => $totals['totalExcluding'] ?? '0.00',
                'vatTotal' => $totals['totalVat'] ?? '0.00',
                'total' => $totals['totalIncluding'] ?? '0.00',
            ],
        ];
    }

    private function applyFilters(\Doctrine\ORM\QueryBuilder $qb, array $filters): void
    {
        $a = $qb->getRootAliases()[0];

        if (isset($filters['currency'])) {
            $qb->andWhere("$a.currency = :currency")
                ->setParameter('currency', $filters['currency']);
        }

        if (isset($filters['status'])) {
            $qb->andWhere("$a.status = :status")
                ->setParameter('status', ProformaStatus::from($filters['status']));
        }

        if (isset($filters['search']) && is_string($filters['search'])) {
            SearchTerms::applyTo($qb, $filters['search'], ["$a.number", 'c.name', 'c.cui', 'c.cnp', 'c.vatCode']);
        }

        if (isset($filters['dateFrom'])) {
            $qb->andWhere("$a.issueDate >= :dateFrom")
                ->setParameter('dateFrom', new \DateTime($filters['dateFrom']));
        }

        if (isset($filters['dateTo'])) {
            $qb->andWhere("$a.issueDate <= :dateTo")
                ->setParameter('dateTo', new \DateTime($filters['dateTo']));
        }

        if (isset($filters['convertedToInvoice']) && in_array($filters['convertedToInvoice'], ['yes', 'no'], true)) {
            if ($filters['convertedToInvoice'] === 'yes') {
                $qb->andWhere("$a.convertedInvoice IS NOT NULL");
            } else {
                $qb->andWhere("$a.convertedInvoice IS NULL");
            }
        }

        if (isset($filters['expired']) && in_array($filters['expired'], ['yes', 'no', 'unresolved'], true)) {
            if ($filters['expired'] === 'yes') {
                $qb->andWhere("$a.validUntil IS NOT NULL AND $a.validUntil < :today")
                    ->setParameter('today', new \DateTime('today'));
            } elseif ($filters['expired'] === 'unresolved') {
                // Past its validity and still open: "yes" above also returns converted, cancelled
                // and rejected proformas, which need no follow-up.
                $qb->andWhere("$a.validUntil IS NOT NULL AND $a.validUntil < :today")
                    ->andWhere("$a.convertedInvoice IS NULL")
                    ->andWhere("$a.status NOT IN (:closedStatuses)")
                    ->setParameter('today', new \DateTime('today'))
                    ->setParameter('closedStatuses', self::CLOSED_STATUSES);
            } else {
                $qb->andWhere("$a.validUntil IS NULL OR $a.validUntil >= :today")
                    ->setParameter('today', new \DateTime('today'));
            }
        }

        if (!empty($filters['expiringSoon']) && filter_var($filters['expiringSoon'], FILTER_VALIDATE_BOOLEAN)) {
            $qb->andWhere("$a.validUntil BETWEEN :expiringFrom AND :expiringTo")
                ->andWhere("$a.convertedInvoice IS NULL")
                ->andWhere("$a.status NOT IN (:expiringClosedStatuses)")
                ->setParameter('expiringFrom', new \DateTime('today'))
                ->setParameter('expiringTo', new \DateTime('today +' . self::EXPIRING_DAYS . ' days'))
                ->setParameter('expiringClosedStatuses', self::CLOSED_STATUSES);
        }
    }

    /** Statuses after which a proforma needs no follow-up. */
    private const CLOSED_STATUSES = [ProformaStatus::CONVERTED, ProformaStatus::CANCELLED, ProformaStatus::REJECTED];

    /** "Expiring soon" means a validity date from today to this many days ahead. */
    public const EXPIRING_DAYS = 7;

    /**
     * The blocks above the list and the counts on its quick filters, for the whole company and
     * without the list filters. One query grouped by currency: amounts are added per currency only.
     *
     * @return array{summary: array<string, mixed>, counts: array<string, int>}
     */
    public function listSummary(Company $company): array
    {
        // The dates are written into the SQL because each one is used several times; both come
        // from date() and hold only digits and dashes.
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $soon = (new \DateTimeImmutable('today +' . self::EXPIRING_DAYS . ' days'))->format('Y-m-d');
        $open = "p.converted_invoice_id IS NULL AND p.status NOT IN ('converted', 'cancelled', 'rejected')";
        $awaiting = "p.status = 'sent'";
        $accepted = "p.status = 'accepted' AND p.converted_invoice_id IS NULL";
        $expiring = "$open AND p.valid_until BETWEEN '$today' AND '$soon'";
        $expired = "$open AND p.valid_until < '$today'";

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT p.currency,
                    COUNT(*) AS all_n,
                    COALESCE(SUM(p.status = 'draft'), 0) AS drafts_n,
                    COALESCE(SUM($awaiting), 0) AS awaiting_n,
                    COALESCE(SUM(CASE WHEN $awaiting THEN p.total ELSE 0 END), 0) AS awaiting_t,
                    COALESCE(SUM($accepted), 0) AS accepted_n,
                    COALESCE(SUM(CASE WHEN $accepted THEN p.total ELSE 0 END), 0) AS accepted_t,
                    COALESCE(SUM($expiring), 0) AS expiring_n,
                    COALESCE(SUM(CASE WHEN $expiring THEN p.total ELSE 0 END), 0) AS expiring_t,
                    MIN(CASE WHEN $expiring THEN p.valid_until END) AS expiring_first,
                    COALESCE(SUM($expired), 0) AS expired_n,
                    COALESCE(SUM(p.converted_invoice_id IS NOT NULL), 0) AS invoiced_n
             FROM proforma_invoice p
             WHERE p.company_id = :c AND p.deleted_at IS NULL
             GROUP BY p.currency",
            ['c' => $company->getId()->toRfc4122()],
        );

        $counts = ['all' => 0, 'drafts' => 0, 'awaitingResponse' => 0, 'acceptedNotInvoiced' => 0, 'expiringSoon' => 0, 'expired' => 0, 'invoiced' => 0];
        $blocks = [
            'awaitingResponse' => ['count' => 0, 'totals' => []],
            'acceptedNotInvoiced' => ['count' => 0, 'totals' => []],
            'expiringSoon' => ['count' => 0, 'totals' => [], 'firstValidUntil' => null],
        ];
        $prefix = ['awaitingResponse' => 'awaiting', 'acceptedNotInvoiced' => 'accepted', 'expiringSoon' => 'expiring'];

        foreach ($rows as $row) {
            $counts['all'] += (int) $row['all_n'];
            $counts['drafts'] += (int) $row['drafts_n'];
            $counts['expired'] += (int) $row['expired_n'];
            $counts['invoiced'] += (int) $row['invoiced_n'];
            foreach ($prefix as $key => $p) {
                $n = (int) $row[$p . '_n'];
                $counts[$key] += $n;
                $blocks[$key]['count'] += $n;
                if ($n > 0) {
                    $blocks[$key]['totals'][] = ['currency' => (string) $row['currency'], 'amount' => number_format((float) $row[$p . '_t'], 2, '.', '')];
                }
            }
            $first = $row['expiring_first'] !== null ? substr((string) $row['expiring_first'], 0, 10) : null;
            if ($first !== null && ($blocks['expiringSoon']['firstValidUntil'] === null || $first < $blocks['expiringSoon']['firstValidUntil'])) {
                $blocks['expiringSoon']['firstValidUntil'] = $first;
            }
        }

        // Largest amount first, so the main currency of the company leads.
        foreach ($blocks as &$block) {
            usort($block['totals'], static fn (array $x, array $y): int => (float) $y['amount'] <=> (float) $x['amount']);
        }
        unset($block);

        return ['summary' => $blocks, 'counts' => $counts];
    }
}
