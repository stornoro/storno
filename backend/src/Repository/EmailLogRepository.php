<?php

namespace App\Repository;

use App\Entity\Company;
use App\Entity\DeliveryNote;
use App\Entity\EmailEvent;
use App\Entity\EmailLog;
use App\Entity\Invoice;
use App\Entity\Organization;
use App\Entity\Receipt;
use App\Enum\EmailEventType;
use App\Enum\EmailStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EmailLog>
 */
class EmailLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EmailLog::class);
    }

    public function findAllPaginated(int $page = 1, int $limit = 10, ?string $search = null, ?string $category = null, ?string $status = null): array
    {
        $qb = $this->createQueryBuilder('el')
            ->orderBy('el.sentAt', 'DESC');

        if ($search) {
            $qb->andWhere('el.toEmail LIKE :search OR el.subject LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        if ($category) {
            $qb->andWhere('el.category = :category')
                ->setParameter('category', $category);
        }

        if ($status) {
            $statusEnum = EmailStatus::tryFrom($status);
            if ($statusEnum) {
                $qb->andWhere('el.status = :status')
                    ->setParameter('status', $statusEnum);
            }
        }

        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(el.id)')->getQuery()->getSingleScalarResult();

        $data = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['data' => $data, 'total' => $total];
    }

    public function findByCompanyPaginated(Company $company, int $page = 1, int $limit = 20): array
    {
        return $this->createQueryBuilder('el')
            ->where('el.company = :company')
            ->setParameter('company', $company)
            ->orderBy('el.sentAt', 'DESC')
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findByInvoice(Invoice $invoice): array
    {
        return $this->createQueryBuilder('el')
            ->leftJoin('el.events', 'ev')
            ->addSelect('ev')
            ->where('el.invoice = :invoice')
            ->setParameter('invoice', $invoice)
            ->orderBy('el.sentAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findBySesMessageId(string $messageId): ?EmailLog
    {
        return $this->createQueryBuilder('el')
            ->where('el.sesMessageId = :messageId')
            ->setParameter('messageId', $messageId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByDeliveryNote(DeliveryNote $deliveryNote): array
    {
        return $this->createQueryBuilder('el')
            ->leftJoin('el.events', 'ev')
            ->addSelect('ev')
            ->where('el.deliveryNote = :deliveryNote')
            ->setParameter('deliveryNote', $deliveryNote)
            ->orderBy('el.sentAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findByReceipt(Receipt $receipt): array
    {
        return $this->createQueryBuilder('el')
            ->leftJoin('el.events', 'ev')
            ->addSelect('ev')
            ->where('el.receipt = :receipt')
            ->setParameter('receipt', $receipt)
            ->orderBy('el.sentAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Number of document emails (any status) attempted by an organization since a point in time.
     *
     * @param string[] $categories
     */
    public function countByOrganizationSince(Organization $organization, \DateTimeInterface $since, array $categories): int
    {
        return (int) $this->createQueryBuilder('el')
            ->select('COUNT(el.id)')
            ->join('el.company', 'c')
            ->where('c.organization = :org')
            ->andWhere('el.sentAt >= :since')
            ->andWhere('el.category IN (:categories)')
            ->setParameter('org', $organization)
            ->setParameter('since', $since)
            ->setParameter('categories', $categories)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * What the mail servers said about an organization's emails through the platform sender:
     * how many went out, how many hit a mailbox that does not exist, how many were reported as spam.
     *
     * @return array{sent: int, bounced: int, complaints: int}
     */
    public function reputationCounts(Organization $organization, \DateTimeInterface $since): array
    {
        $sent = (int) $this->createQueryBuilder('el')
            ->select('COUNT(el.id)')
            ->join('el.company', 'c')
            ->where('c.organization = :org')
            ->andWhere('el.sentAt >= :since')
            ->andWhere('el.sesMessageId IS NOT NULL')
            ->setParameter('org', $organization)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();

        $events = fn (EmailEventType $type, bool $permanentOnly) => (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT el.id)')
            ->from(EmailEvent::class, 'ev')
            ->join('ev.emailLog', 'el')
            ->join('el.company', 'c')
            ->where('c.organization = :org')
            ->andWhere('el.sentAt >= :since')
            ->andWhere('ev.eventType = :type')
            ->andWhere($permanentOnly ? "ev.bounceType = 'Permanent'" : '1 = 1')
            ->setParameter('org', $organization)
            ->setParameter('since', $since)
            ->setParameter('type', $type)
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'sent' => $sent,
            'bounced' => $events(EmailEventType::BOUNCE, true),
            'complaints' => $events(EmailEventType::COMPLAINT, false),
        ];
    }

    /**
     * @return array<string, int> status value => number of emails
     */
    public function countByBatch(string $batchId): array
    {
        $rows = $this->createQueryBuilder('el')
            ->select('el.status AS status', 'COUNT(el.id) AS total')
            ->where('el.batchId = :batch')
            ->setParameter('batch', $batchId)
            ->groupBy('el.status')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $status = $row['status'] instanceof EmailStatus ? $row['status']->value : (string) $row['status'];
            $counts[$status] = (int) $row['total'];
        }

        return $counts;
    }

    public function findOneByBatch(string $batchId): ?EmailLog
    {
        return $this->createQueryBuilder('el')
            ->where('el.batchId = :batch')
            ->setParameter('batch', $batchId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Emails of a batch that did not go out, with the reason.
     *
     * @return EmailLog[]
     */
    public function findFailedByBatch(string $batchId, int $limit = 100): array
    {
        return $this->createQueryBuilder('el')
            ->where('el.batchId = :batch')
            ->andWhere('el.status IN (:statuses)')
            ->setParameter('batch', $batchId)
            ->setParameter('statuses', [EmailStatus::FAILED, EmailStatus::BOUNCED])
            ->orderBy('el.sentAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
