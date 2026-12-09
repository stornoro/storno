<?php

namespace App\Repository;

use App\Entity\Company;
use App\Entity\TrialBalance;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TrialBalance>
 */
class TrialBalanceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrialBalance::class);
    }

    /**
     * @return TrialBalance[]
     */
    public function findByCompanyAndYear(Company $company, int $year): array
    {
        return $this->createQueryBuilder('tb')
            ->andWhere('tb.company = :company')
            ->andWhere('tb.year = :year')
            ->andWhere('tb.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('year', $year)
            ->orderBy('tb.month', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByCompanyAndContentHash(Company $company, string $contentHash): ?TrialBalance
    {
        return $this->createQueryBuilder('tb')
            ->andWhere('tb.company = :company')
            ->andWhere('tb.contentHash = :hash')
            ->andWhere('tb.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('hash', $contentHash)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByCompanyYearMonth(Company $company, int $year, int $month): ?TrialBalance
    {
        return $this->createQueryBuilder('tb')
            ->andWhere('tb.company = :company')
            ->andWhere('tb.year = :year')
            ->andWhere('tb.month = :month')
            ->andWhere('tb.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Removes the deleted balances of a month for good and returns their stored file paths.
     *
     * A deleted balance stays in the table and still holds the one-per-month unique key, so the
     * month could never be uploaded again. Plain SQL, because the soft delete filter hides
     * these rows from the ORM.
     *
     * @return string[]
     */
    public function purgeDeletedForMonth(Company $company, int $year, int $month): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $rows = $connection->fetchAllAssociative(
            'SELECT id, storage_path FROM trial_balance
             WHERE company_id = :company AND year = :year AND month = :month AND deleted_at IS NOT NULL',
            ['company' => (string) $company->getId(), 'year' => $year, 'month' => $month],
        );

        $paths = [];
        foreach ($rows as $row) {
            $connection->executeStatement('DELETE FROM trial_balance_row WHERE trial_balance_id = :id', ['id' => $row['id']]);
            $connection->executeStatement('DELETE FROM trial_balance WHERE id = :id', ['id' => $row['id']]);
            if ($row['storage_path']) {
                $paths[] = $row['storage_path'];
            }
        }

        return $paths;
    }
}
