<?php

namespace App\Repository;

use App\Util\SearchTerms;
use App\Entity\Company;
use App\Entity\RecurringInvoice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RecurringInvoice>
 */
class RecurringInvoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RecurringInvoice::class);
    }

    public function findWithDetails(string $uuid): ?RecurringInvoice
    {
        return $this->createQueryBuilder('ri')
            ->leftJoin('ri.client', 'c')->addSelect('c')
            ->leftJoin('ri.company', 'co')->addSelect('co')
            ->leftJoin('ri.lines', 'ril')->addSelect('ril')
            ->leftJoin('ri.documentSeries', 'ds')->addSelect('ds')
            ->where('ri.id = :id')
            ->andWhere('ri.deletedAt IS NULL')
            ->setParameter('id', $uuid)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** "Due soon" means a next issue date from today to this many days ahead. */
    public const DUE_SOON_DAYS = 7;

    public function findByCompanyPaginated(Company $company, array $filters = [], int $page = 1, int $limit = 20): array
    {
        // The id comes last in the order so templates created in the same second keep their place between pages.
        $qb = $this->createQueryBuilder('ri')
            ->leftJoin('ri.client', 'c')->addSelect('c')
            ->where('ri.company = :company')
            ->andWhere('ri.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->orderBy('ri.createdAt', 'DESC')
            ->addOrderBy('ri.id', 'DESC');

        if (isset($filters['search']) && is_string($filters['search'])) {
            SearchTerms::applyTo($qb, $filters['search'], ['ri.reference', 'c.name', 'c.cui', 'c.cnp', 'c.vatCode']);
        }

        if (isset($filters['isActive'])) {
            $qb->andWhere('ri.isActive = :isActive')
                ->setParameter('isActive', filter_var($filters['isActive'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['frequency'])) {
            $qb->andWhere('ri.frequency = :frequency')
                ->setParameter('frequency', $filters['frequency']);
        }

        $today = new \DateTime('today');
        if (($filters['due'] ?? null) === 'soon') {
            // Active, next issue within the window, and not stopped before that date.
            $qb->andWhere('ri.isActive = true')
                ->andWhere('ri.nextIssuanceDate BETWEEN :dueFrom AND :dueTo')
                ->andWhere('ri.stopDate IS NULL OR ri.stopDate >= ri.nextIssuanceDate')
                ->setParameter('dueFrom', $today)
                ->setParameter('dueTo', new \DateTime('today +' . self::DUE_SOON_DAYS . ' days'));
        } elseif (($filters['due'] ?? null) === 'past') {
            // Active and its next issue date has already gone by.
            $qb->andWhere('ri.isActive = true')
                ->andWhere('ri.nextIssuanceDate < :dueToday')
                ->setParameter('dueToday', $today);
        }

        if (!empty($filters['failed']) && filter_var($filters['failed'], FILTER_VALIDATE_BOOLEAN)) {
            $qb->andWhere('ri.lastFailedAt IS NOT NULL');
        }

        $qb->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit);

        $paginator = new Paginator($qb);
        $data = iterator_to_array($paginator);
        $this->loadLines($data);

        return [
            'data' => $data,
            'total' => count($paginator),
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * Loads the lines of these templates in one query. The totals of a row are computed from its
     * lines; without this each row would load its own lines on first use.
     *
     * @param RecurringInvoice[] $templates
     */
    public function loadLines(array $templates): void
    {
        $ids = [];
        foreach ($templates as $ri) {
            if ($ri instanceof RecurringInvoice && $ri->getId() !== null) {
                $ids[] = $ri->getId()->toRfc4122();
            }
        }
        if ($ids === []) {
            return;
        }

        // Hydrating the join fills the line collections of the templates already in memory.
        $this->createQueryBuilder('ri')
            ->leftJoin('ri.lines', 'ril')->addSelect('ril')
            ->where('ri.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Counts for the quick filters of the list, for the whole company and without the list filters.
     * Each count uses the same condition as the matching filter of findByCompanyPaginated().
     *
     * @return array{all: int, active: int, paused: int, dueSoon: int, overdue: int, failed: int}
     */
    public function listCounts(Company $company): array
    {
        // Both dates come from date() and hold only digits and dashes.
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $soon = (new \DateTimeImmutable('today +' . self::DUE_SOON_DAYS . ' days'))->format('Y-m-d');

        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT COUNT(*) AS all_n,
                    COALESCE(SUM(ri.is_active = 1), 0) AS active_n,
                    COALESCE(SUM(ri.is_active = 0), 0) AS paused_n,
                    COALESCE(SUM(ri.is_active = 1 AND ri.next_issuance_date BETWEEN '$today' AND '$soon'
                        AND (ri.stop_date IS NULL OR ri.stop_date >= ri.next_issuance_date)), 0) AS due_soon_n,
                    COALESCE(SUM(ri.is_active = 1 AND ri.next_issuance_date < '$today'), 0) AS overdue_n,
                    COALESCE(SUM(ri.last_failed_at IS NOT NULL), 0) AS failed_n
             FROM recurring_invoice ri
             WHERE ri.company_id = :c AND ri.deleted_at IS NULL",
            ['c' => $company->getId()->toRfc4122()],
        ) ?: [];

        return [
            'all' => (int) ($row['all_n'] ?? 0),
            'active' => (int) ($row['active_n'] ?? 0),
            'paused' => (int) ($row['paused_n'] ?? 0),
            'dueSoon' => (int) ($row['due_soon_n'] ?? 0),
            'overdue' => (int) ($row['overdue_n'] ?? 0),
            'failed' => (int) ($row['failed_n'] ?? 0),
        ];
    }

    /**
     * The active templates of the company with their lines and clients, for the estimated totals
     * above the list.
     *
     * @return RecurringInvoice[]
     */
    public function findActiveWithLines(Company $company): array
    {
        return $this->createQueryBuilder('ri')
            ->leftJoin('ri.client', 'c')->addSelect('c')
            ->leftJoin('ri.lines', 'ril')->addSelect('ril')
            ->where('ri.company = :company')
            ->andWhere('ri.deletedAt IS NULL')
            ->andWhere('ri.isActive = true')
            ->setParameter('company', $company)
            ->orderBy('ri.nextIssuanceDate', 'ASC')
            ->addOrderBy('ri.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** The template whose latest attempt to issue failed most recently, or null. */
    public function findLatestFailed(Company $company): ?RecurringInvoice
    {
        return $this->createQueryBuilder('ri')
            ->leftJoin('ri.client', 'c')->addSelect('c')
            ->where('ri.company = :company')
            ->andWhere('ri.deletedAt IS NULL')
            ->andWhere('ri.lastFailedAt IS NOT NULL')
            ->setParameter('company', $company)
            ->orderBy('ri.lastFailedAt', 'DESC')
            ->addOrderBy('ri.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Ids of the active templates due on or before the date, oldest first.
     *
     * @return list<string>
     */
    public function findDueIds(\DateTimeInterface $date, ?int $limit = null): array
    {
        $qb = $this->createQueryBuilder('ri')
            ->select('ri.id')
            ->where('ri.isActive = true')
            ->andWhere('ri.deletedAt IS NULL')
            ->andWhere('ri.nextIssuanceDate <= :date')
            ->andWhere('ri.stopDate IS NULL OR ri.stopDate >= :date')
            ->setParameter('date', $date)
            ->orderBy('ri.nextIssuanceDate', 'ASC')
            ->addOrderBy('ri.id', 'ASC');
        if ($limit !== null) {
            $qb->setMaxResults($limit);
        }

        return array_map(static fn (array $row): string => (string) $row['id'], $qb->getQuery()->getScalarResult());
    }

    /**
     * The templates with these ids, with client, lines, company and series loaded.
     *
     * @param list<string> $ids
     *
     * @return RecurringInvoice[]
     */
    public function findForProcessing(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('ri')
            ->leftJoin('ri.client', 'c')->addSelect('c')
            ->leftJoin('ri.lines', 'ril')->addSelect('ril')
            ->leftJoin('ri.company', 'co')->addSelect('co')
            ->leftJoin('ri.documentSeries', 'ds')->addSelect('ds')
            ->where('ri.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('ri.nextIssuanceDate', 'ASC')
            ->addOrderBy('ri.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The templates due on or before the date, oldest first.
     *
     * The limit counts templates. The ids are selected first because a row limit on a query
     * that joins the lines would cut the last template off with part of its lines.
     *
     * @return RecurringInvoice[]
     */
    public function findDueForProcessing(\DateTimeInterface $date, int $limit = 100): array
    {
        return $this->findForProcessing($this->findDueIds($date, $limit));
    }
}
