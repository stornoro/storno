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

    /** @return list<ProductGroupingSuggestion> */
    public function findOpen(Company $company, int $limit = 50): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.company = :company')
            ->andWhere('s.status = :status')
            ->setParameter('company', $company)
            ->setParameter('status', ProductGroupingSuggestion::STATUS_OPEN)
            ->orderBy('s.confidence', 'DESC')
            ->addOrderBy('s.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
