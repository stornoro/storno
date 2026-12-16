<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductAlias;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProductAlias>
 */
class ProductAliasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProductAlias::class);
    }

    /** The alias for this exact text and unit, with its product (deleted products excluded). */
    public function findExact(Company $company, string $name, string $unit): ?ProductAlias
    {
        return $this->createQueryBuilder('a')
            ->addSelect('p')
            ->join('a.product', 'p')
            ->where('a.company = :c AND a.name = :n AND a.unitOfMeasure = :u')
            ->setParameter('c', $company)
            ->setParameter('n', mb_substr(trim($name), 0, 255))
            ->setParameter('u', $unit)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Unlocked aliases under these keys, or under keys that start with $prefix, with their
     * products. Bounded by $limit.
     *
     * @param list<string> $keys
     *
     * @return list<ProductAlias>
     */
    public function findByKeys(Company $company, string $unit, array $keys, ?string $prefix, int $limit): array
    {
        $qb = $this->createQueryBuilder('a')
            ->addSelect('p')
            ->join('a.product', 'p')
            ->where('a.company = :c AND a.unitOfMeasure = :u AND a.locked = false')
            ->setParameter('c', $company)
            ->setParameter('u', $unit)
            ->orderBy('a.lastSeenAt', 'DESC')
            ->setMaxResults($limit);
        $or = [];
        if ($keys !== []) {
            $or[] = 'a.matchKey IN (:keys)';
            $qb->setParameter('keys', $keys);
        }
        if ($prefix !== null) {
            $or[] = 'a.matchKey LIKE :prefix';
            $qb->setParameter('prefix', addcslashes($prefix, '%_\\') . '%');
        }
        if ($or === []) {
            return [];
        }

        return $qb->andWhere(implode(' OR ', $or))->getQuery()->getResult();
    }

    /**
     * The texts of one product with how many invoice lines carry each and the latest invoice
     * date among them.
     *
     * @return list<array{id: string, name: string, unitOfMeasure: string, origin: string, locked: bool, lineCount: int, firstSeenAt: string, lastSeenAt: string}>
     */
    public function variantsOf(Product $product): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT a.id, a.name, a.unit_of_measure, a.origin, a.locked, a.first_seen_at, a.last_seen_at,
                    COUNT(il.id) AS line_count, MAX(i.issue_date) AS last_invoice_date, MIN(i.issue_date) AS first_invoice_date
             FROM product_alias a
             LEFT JOIN invoice_line il ON il.product_id = a.product_id
                  AND LEFT(TRIM(il.description), 255) COLLATE utf8mb4_bin = a.name
                  AND il.unit_of_measure = a.unit_of_measure
             LEFT JOIN invoice i ON i.id = il.invoice_id
             WHERE a.product_id = :p
             GROUP BY a.id, a.name, a.unit_of_measure, a.origin, a.locked, a.first_seen_at, a.last_seen_at
             ORDER BY COALESCE(MAX(i.issue_date), DATE(a.last_seen_at)) DESC, a.name',
            ['p' => $product->getId()->toRfc4122()],
        );

        return array_map(static fn (array $r): array => [
            'id' => $r['id'],
            'name' => $r['name'],
            'unitOfMeasure' => $r['unit_of_measure'],
            'origin' => $r['origin'],
            'locked' => (bool) $r['locked'],
            'lineCount' => (int) $r['line_count'],
            'firstSeenAt' => $r['first_invoice_date'] ?? substr((string) $r['first_seen_at'], 0, 10),
            'lastSeenAt' => $r['last_invoice_date'] ?? substr((string) $r['last_seen_at'], 0, 10),
        ], $rows);
    }

    /**
     * Number of texts of each product that has more than one, for one page of the list.
     *
     * @param list<string> $productIds
     *
     * @return array<string, int>
     */
    public function countsFor(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT product_id, COUNT(*) FROM product_alias WHERE product_id IN (:ids) GROUP BY product_id HAVING COUNT(*) > 1',
            ['ids' => $productIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map('intval', $rows);
    }
}
