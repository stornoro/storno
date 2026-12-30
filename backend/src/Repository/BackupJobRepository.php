<?php

namespace App\Repository;

use App\Entity\BackupJob;
use App\Entity\Company;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BackupJob>
 *
 * @method BackupJob|null find($id, $lockMode = null, $lockVersion = null)
 * @method BackupJob|null findOneBy(array $criteria, array $orderBy = null)
 * @method BackupJob[]    findAll()
 * @method BackupJob[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class BackupJobRepository extends ServiceEntityRepository
{
    /**
     * A pending or running job with no visible change for this long is taken as dead: its worker
     * stopped (crash, deploy, out of memory) or the message never reached one. A restore writes
     * its progress inside its transaction, so a running restore shows no change until it ends.
     * Three hours leaves room for the largest company; a dead job blocks new ones that long.
     */
    public const STALE_AFTER_HOURS = 3;

    public const STALE_ERROR = 'The job stopped without finishing (the worker was restarted or the job never reached it). Start it again.';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BackupJob::class);
    }

    /**
     * Marks the company's dead jobs as failed, so the page shows the failure and a new job can
     * start. Called on every read of the company's jobs, the way remote sign requests expire.
     * The rows are read first and updated one by one, by id: a running restore holds a lock on
     * its own row, and an UPDATE over the company's rows would wait on it.
     */
    public function expireStale(Company $company, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $before = $now->modify(sprintf('-%d hours', self::STALE_AFTER_HOURS));

        /** @var BackupJob[] $jobs */
        $jobs = $this->createQueryBuilder('bj')
            ->andWhere('bj.company = :company')
            ->andWhere('bj.status IN (:statuses)')
            ->andWhere('COALESCE(bj.updatedAt, bj.createdAt) < :before')
            ->setParameter('company', $company)
            ->setParameter('statuses', ['pending', 'processing'])
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        foreach ($jobs as $job) {
            $job->setStatus('failed');
            $job->setCurrentStep(null);
            $job->setErrorMessage(self::STALE_ERROR);
            $job->setCompletedAt($now);
        }
        if ($jobs !== []) {
            $this->getEntityManager()->flush();
        }

        return count($jobs);
    }

    /**
     * @return BackupJob[]
     */
    public function findByCompany(Company $company, int $limit = 20): array
    {
        return $this->createQueryBuilder('bj')
            ->andWhere('bj.company = :company')
            ->setParameter('company', $company)
            ->orderBy('bj.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function hasActiveJob(Company $company): bool
    {
        $count = $this->createQueryBuilder('bj')
            ->select('COUNT(bj.id)')
            ->andWhere('bj.company = :company')
            ->andWhere('bj.status IN (:statuses)')
            ->setParameter('company', $company)
            ->setParameter('statuses', ['pending', 'processing'])
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }
}
