<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\EmailLog;
use App\Entity\EmailSuppression;
use App\Entity\EmailUnsubscribe;
use App\Repository\EmailSuppressionRepository;
use App\Repository\EmailUnsubscribeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the platform sender away from addresses that hurt its reputation:
 * a mailbox that does not exist is suppressed for everyone, a recipient who
 * reported a company's email as spam is unsubscribed from that company.
 *
 * Nothing here flushes. The caller does.
 */
class EmailSuppressionService
{
    public const UNSUBSCRIBE_CATEGORY_COMPLAINT = 'complaint';

    public function __construct(
        private readonly EmailSuppressionRepository $suppressionRepository,
        private readonly EmailUnsubscribeRepository $unsubscribeRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {}

    public function suppress(string $email, string $reason, ?EmailLog $source = null, ?string $detail = null): ?EmailSuppression
    {
        $email = mb_strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if ($this->suppressionRepository->findOneByEmail($email) !== null || $this->isPending(EmailSuppression::class, $email)) {
            return null;
        }

        $suppression = (new EmailSuppression($email, $reason))
            ->setDetail($detail)
            ->setEmailLogId($source?->getId());
        $this->entityManager->persist($suppression);

        $this->logger->notice('Email address suppressed', ['email' => $email, 'reason' => $reason]);

        return $suppression;
    }

    /**
     * A spam report against a company's email: that company stops writing to the address.
     * Without a company (a platform email) the address leaves every platform mailing.
     */
    public function recordComplaint(string $email, ?Company $company): void
    {
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if ($this->unsubscribeRepository->isUnsubscribed($email, $company) || $this->isPending(EmailUnsubscribe::class, $email, $company)) {
            return;
        }

        $unsubscribe = (new EmailUnsubscribe())
            ->setEmail($email)
            ->setCompany($company)
            ->setCategory($company ? self::UNSUBSCRIBE_CATEGORY_COMPLAINT : 'all');
        $this->entityManager->persist($unsubscribe);

        $this->logger->notice('Recipient unsubscribed after a spam complaint', [
            'email' => $email,
            'companyId' => $company?->getId()?->toRfc4122(),
        ]);
    }

    /** One SES event can name the same address twice; the first row is not flushed yet. */
    private function isPending(string $class, string $email, ?Company $company = null): bool
    {
        foreach ($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if (!$entity instanceof $class || mb_strtolower($entity->getEmail()) !== mb_strtolower($email)) {
                continue;
            }
            if ($entity instanceof EmailUnsubscribe && $entity->getCompany() !== $company) {
                continue;
            }

            return true;
        }

        return false;
    }
}
