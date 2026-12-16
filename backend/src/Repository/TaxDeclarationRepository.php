<?php

namespace App\Repository;

use App\Entity\Company;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationStatus;
use App\Enum\DeclarationType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TaxDeclaration>
 */
class TaxDeclarationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TaxDeclaration::class);
    }

    public function findByCompanyPaginated(Company $company, array $filters = [], int $page = 1, int $limit = 10): array
    {
        $qb = $this->createQueryBuilder('d')
            ->where('d.company = :company')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->orderBy('d.createdAt', 'DESC');

        if (!empty($filters['type'])) {
            $qb->andWhere('d.type = :type')
                ->setParameter('type', DeclarationType::from($filters['type']));
        }

        if (!empty($filters['status'])) {
            $qb->andWhere('d.status = :status')
                ->setParameter('status', DeclarationStatus::from($filters['status']));
        }

        if (!empty($filters['year'])) {
            $qb->andWhere('d.year = :year')
                ->setParameter('year', (int) $filters['year']);
        }

        if (!empty($filters['month'])) {
            $qb->andWhere('d.month = :month')
                ->setParameter('month', (int) $filters['month']);
        }

        $total = (clone $qb)
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $items = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    public function findByPeriod(Company $company, DeclarationType $type, int $year, int $month): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.company = :company')
            ->andWhere('d.type = :type')
            ->andWhere('d.year = :year')
            ->andWhere('d.month = :month')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('type', $type)
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->orderBy('d.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param DeclarationStatus[] $statuses
     * @return TaxDeclaration[]
     */
    public function findByCompanyAndStatuses(Company $company, array $statuses): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.company = :company')
            ->andWhere('d.status IN (:statuses)')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('statuses', $statuses)
            ->orderBy('d.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The last month of a declaration's reporting period, as year * 100 + month: the stored month for a
     * monthly one, the month that closes the quarter for a quarterly one (D398 is always quarterly),
     * December for an annual one. The overview groups and pages by this key.
     */
    private const PERIOD_KEY_SQL = "d.year * 100 + CASE WHEN d.period_type = 'annual' THEN 12 WHEN d.period_type = 'quarterly' OR d.type = 'd398' THEN CEIL(d.month / 3) * 3 ELSE d.month END";

    /**
     * Every live declaration of the company, without its data, for matching against the calendar.
     * `tip_decont`, `tip_d394` and `trimestru` come from the rows of an uploaded XML and tell a
     * quarterly filing that was stored with the form's default period type.
     *
     * @return list<array{id: string, type: string, status: string, year: int, month: int, period_type: string,
     *   dosar_id: ?string, created_at: string, updated_at: ?string, submitted_at: ?string, accepted_at: ?string,
     *   tip_decont: ?string, tip_d394: ?string, trimestru: ?string}>
     */
    public function findReconciliationRows(Company $company): array
    {
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT d.id, d.type, d.status, d.year, d.month, d.period_type, d.dosar_id, d.created_at, d.updated_at, d.submitted_at, d.accepted_at,
                    JSON_UNQUOTE(JSON_EXTRACT(d.data, '$.rows.tip_decont')) AS tip_decont,
                    JSON_UNQUOTE(JSON_EXTRACT(d.data, '$.rows.tip_D394')) AS tip_d394,
                    JSON_UNQUOTE(JSON_EXTRACT(d.data, '$.rows.trimestru')) AS trimestru
             FROM tax_declaration d
             WHERE d.company_id = :company AND d.deleted_at IS NULL
             ORDER BY d.created_at DESC",
            ['company' => $company->getId()->toRfc4122()],
        )->fetchAllAssociative();

        return array_map(static function (array $r): array {
            $r['year'] = (int) $r['year'];
            $r['month'] = (int) $r['month'];
            foreach (['tip_decont', 'tip_d394', 'trimestru'] as $k) {
                $r[$k] = ($r[$k] === null || $r[$k] === 'null') ? null : (string) $r[$k];
            }

            return $r;
        }, $rows);
    }

    /**
     * Live declarations of the company per status, for the given year and form when set.
     *
     * @return array<string, int>
     */
    public function countByStatus(Company $company, ?DeclarationType $type, ?int $year): array
    {
        [$where, $params] = $this->overviewWhere($company, $type, $year, []);
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT d.status, COUNT(*) AS n FROM tax_declaration d WHERE $where GROUP BY d.status",
            $params,
            ['statuses' => \Doctrine\DBAL\ArrayParameterType::STRING],
        )->fetchAllAssociative();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * One page of reporting periods (see PERIOD_KEY_SQL) that hold at least one declaration matching
     * the filters, newest first, and how many such periods there are.
     *
     * @param list<string> $statuses empty for any status
     * @return array{keys: list<int>, total: int}
     */
    public function findPeriodKeys(Company $company, ?DeclarationType $type, ?int $year, array $statuses, int $page, int $limit): array
    {
        [$where, $params] = $this->overviewWhere($company, $type, $year, $statuses);
        $conn = $this->getEntityManager()->getConnection();
        $types = ['statuses' => \Doctrine\DBAL\ArrayParameterType::STRING];
        $total = (int) $conn->executeQuery(
            sprintf('SELECT COUNT(DISTINCT %s) FROM tax_declaration d WHERE %s', self::PERIOD_KEY_SQL, $where),
            $params,
            $types,
        )->fetchOne();
        $keys = $conn->executeQuery(
            sprintf('SELECT DISTINCT %s AS period_key FROM tax_declaration d WHERE %s ORDER BY period_key DESC LIMIT %d OFFSET %d', self::PERIOD_KEY_SQL, $where, $limit, ($page - 1) * $limit),
            $params,
            $types,
        )->fetchFirstColumn();

        return ['keys' => array_map('intval', $keys), 'total' => $total];
    }

    /**
     * The declarations matching the filters whose reporting period ends in one of the given keys,
     * newest period first, then by creation date (newest first).
     *
     * @param list<int> $keys
     * @param list<string> $statuses
     * @return list<array{0: TaxDeclaration, 1: int}> each declaration with its period key
     */
    public function findInPeriods(Company $company, ?DeclarationType $type, ?int $year, array $statuses, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        [$where, $params] = $this->overviewWhere($company, $type, $year, $statuses);
        $params['keys'] = $keys;
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            sprintf('SELECT d.id, %1$s AS period_key FROM tax_declaration d WHERE %2$s AND %1$s IN (:keys) ORDER BY period_key DESC, d.created_at DESC', self::PERIOD_KEY_SQL, $where),
            $params,
            ['statuses' => \Doctrine\DBAL\ArrayParameterType::STRING, 'keys' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
        )->fetchAllAssociative();
        if ($rows === []) {
            return [];
        }

        $entities = [];
        foreach ($this->findBy(['id' => array_map(static fn (array $r) => \Symfony\Component\Uid\Uuid::fromString((string) $r['id']), $rows)]) as $declaration) {
            $entities[$declaration->getId()->toRfc4122()] = $declaration;
        }
        $result = [];
        foreach ($rows as $row) {
            if (isset($entities[(string) $row['id']])) {
                $result[] = [$entities[(string) $row['id']], (int) $row['period_key']];
            }
        }

        return $result;
    }

    /**
     * @param list<string> $statuses
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function overviewWhere(Company $company, ?DeclarationType $type, ?int $year, array $statuses): array
    {
        $where = 'd.company_id = :company AND d.deleted_at IS NULL';
        $params = ['company' => $company->getId()->toRfc4122()];
        if ($type !== null) {
            $where .= ' AND d.type = :type';
            $params['type'] = $type->value;
        }
        if ($year !== null) {
            $where .= ' AND d.year = :year';
            $params['year'] = $year;
        }
        if ($statuses !== []) {
            $where .= ' AND d.status IN (:statuses)';
            $params['statuses'] = $statuses;
        }

        return [$where, $params];
    }

    public function findExisting(Company $company, DeclarationType $type, int $year, int $month): ?TaxDeclaration
    {
        return $this->createQueryBuilder('d')
            ->where('d.company = :company')
            ->andWhere('d.type = :type')
            ->andWhere('d.year = :year')
            ->andWhere('d.month = :month')
            ->andWhere('d.deletedAt IS NULL')
            ->andWhere('d.status NOT IN (:terminalStatuses)')
            ->setParameter('company', $company)
            ->setParameter('type', $type)
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->setParameter('terminalStatuses', [DeclarationStatus::REJECTED, DeclarationStatus::ERROR])
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
