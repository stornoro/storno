<?php

namespace App\Repository;

use App\Entity\EmailSuppression;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EmailSuppression>
 */
class EmailSuppressionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EmailSuppression::class);
    }

    /**
     * The addresses from the list that are suppressed, lower case.
     *
     * @param string[] $addresses
     * @return string[]
     */
    public function findSuppressed(array $addresses): array
    {
        $addresses = array_values(array_unique(array_filter(array_map(
            static fn ($a) => mb_strtolower(trim((string) $a)),
            $addresses,
        ))));
        if ($addresses === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('s')
            ->select('s.email')
            ->where('s.email IN (:emails)')
            ->setParameter('emails', $addresses)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map('strval', $rows);
    }

    public function findOneByEmail(string $email): ?EmailSuppression
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($email))]);
    }

    /**
     * @return array{data: EmailSuppression[], total: int}
     */
    public function findPaginated(int $page, int $limit, ?string $search = null): array
    {
        $qb = $this->createQueryBuilder('s');
        if ($search !== null && $search !== '') {
            $qb->where('s.email LIKE :search')
                ->setParameter('search', '%' . addcslashes(mb_strtolower($search), '%_\\') . '%');
        }

        $total = (int) (clone $qb)->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
        $data = $qb->orderBy('s.createdAt', 'DESC')
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['data' => $data, 'total' => $total];
    }
}
