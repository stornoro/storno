<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Company;
use App\Entity\ProductGroupingSuggestion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProductGroupingSuggestion>
 */
class ProductGroupingSuggestionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProductGroupingSuggestion::class);
    }

    /**
     * Open suggestions: those that fail no check first, then the most confident.
     *
     * @return list<ProductGroupingSuggestion>
     */
    public function findOpen(Company $company, int $limit = 50): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect("CASE WHEN s.checks = '' THEN 0 ELSE 1 END AS HIDDEN failsChecks")
            ->andWhere('s.company = :company')
            ->andWhere('s.status = :status')
            ->setParameter('company', $company)
            ->setParameter('status', ProductGroupingSuggestion::STATUS_OPEN)
            ->orderBy('failsChecks', 'ASC')
            ->addOrderBy('s.confidence', 'DESC')
            ->addOrderBy('s.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
