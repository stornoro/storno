<?php

namespace App\Repository;

use App\Entity\BackupJob;
use App\Entity\Company;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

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
     *
     * A restore runs inside one transaction and holds a lock on its own row for its whole run.
     * The rows are picked with FOR UPDATE SKIP LOCKED, so a locked (still running) job is
     * skipped instead of making the status request wait on it, and a job that finished in the
     * meantime is never turned back into a failure: the UPDATE repeats the status condition.
     */
    public function expireStale(Company $company, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $before = $now->modify(sprintf('-%d hours', self::STALE_AFTER_HOURS))->format('Y-m-d H:i:s');
        $conn = $this->getEntityManager()->getConnection();

        $ids = $conn->transactional(function (Connection $conn) use ($company, $before, $now): array {
            $ids = $conn->fetchFirstColumn(
                "SELECT id FROM backup_job
                 WHERE company_id = ? AND status IN ('pending', 'processing') AND COALESCE(updated_at, created_at) < ?
                 FOR UPDATE SKIP LOCKED",
                [(string) $company->getId(), $before],
            );
            if ($ids !== []) {
                $conn->executeStatement(
                    "UPDATE backup_job SET status = 'failed', current_step = NULL, error_message = ?, completed_at = ?
                     WHERE id IN (?) AND status IN ('pending', 'processing')",
                    [self::STALE_ERROR, $now->format('Y-m-d H:i:s'), $ids],
                    [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING],
                );
            }

            return $ids;
        });

        // Jobs already loaded in this request would still show their old status.
        $em = $this->getEntityManager();
        foreach ($ids as $id) {
            $job = $em->getUnitOfWork()->tryGetById(Uuid::fromString($id), BackupJob::class);
            if ($job instanceof BackupJob) {
                $em->refresh($job);
            }
        }

        return \count($ids);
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
