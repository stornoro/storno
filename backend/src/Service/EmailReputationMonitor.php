<?php

namespace App\Service;

use App\Entity\Organization;
use App\Entity\User;
use App\Enum\OrganizationRole;
use App\Repository\EmailLogRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Stops the document emails of one organization before its bounces and spam reports
 * cost every other organization the shared platform sender.
 *
 * Looked at after each bounce or complaint, over the emails the organization sent
 * through the platform sender in the last WINDOW_DAYS days (or since an administrator
 * resumed it, if that is more recent).
 */
class EmailReputationMonitor
{
    public const NOTIFICATION_TYPE = 'email.sending_paused';

    public const WINDOW_DAYS = 7;

    /** Below this many emails a rate says nothing. */
    public const MIN_SAMPLE = 50;

    /** Share of emails that hit a mailbox that does not exist. */
    public const MAX_BOUNCE_RATE = 0.08;

    /** Share of emails reported as spam, with at least MIN_COMPLAINTS reports. */
    public const MAX_COMPLAINT_RATE = 0.005;
    public const MIN_COMPLAINTS = 3;

    public function __construct(
        private readonly EmailLogRepository $emailLogRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly NotificationService $notificationService,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return bool true when this call paused the organization
     */
    public function evaluate(Organization $org): bool
    {
        if ($org->isEmailSendingPaused()) {
            return false;
        }

        $counts = $this->emailLogRepository->reputationCounts($org, $this->windowStart($org));
        $reason = self::verdict($counts['sent'], $counts['bounced'], $counts['complaints']);
        if ($reason === null) {
            return false;
        }

        $org->pauseEmailSending($reason);
        $this->entityManager->flush();

        $this->logger->critical('Document emails paused for organization', $counts + [
            'organizationId' => (string) $org->getId(),
            'organization' => $org->getName(),
            'reason' => $reason,
        ]);

        $this->notify($org, $reason);

        return true;
    }

    /** The reason to pause, or null while the numbers are acceptable. */
    public static function verdict(int $sent, int $bounced, int $complaints): ?string
    {
        if ($sent < self::MIN_SAMPLE) {
            return null;
        }

        if ($bounced / $sent >= self::MAX_BOUNCE_RATE) {
            return sprintf('%d of %d emails in %d days reached a mailbox that does not exist (%.1f%%).', $bounced, $sent, self::WINDOW_DAYS, 100 * $bounced / $sent);
        }

        if ($complaints >= self::MIN_COMPLAINTS && $complaints / $sent >= self::MAX_COMPLAINT_RATE) {
            return sprintf('%d of %d emails in %d days were reported as spam (%.1f%%).', $complaints, $sent, self::WINDOW_DAYS, 100 * $complaints / $sent);
        }

        return null;
    }

    public function windowStart(Organization $org): \DateTimeImmutable
    {
        $start = new \DateTimeImmutable(sprintf('-%d days', self::WINDOW_DAYS));
        // Stored to the second, like sent_at: start one second later so that nothing
        // sent before the resume slips back into the count
        $resumedAt = $org->getEmailSendingResumedAt()?->modify('+1 second');

        return $resumedAt !== null && $resumedAt > $start ? $resumedAt : $start;
    }

    /** The owners of the organization and the platform administrators. A failure here never undoes the pause. */
    private function notify(Organization $org, string $reason): void
    {
        try {
            $recipients = [];
            foreach ($org->getMemberships() as $membership) {
                $user = $membership->getUser();
                if ($user && $membership->isActive() && $membership->getRole() === OrganizationRole::OWNER) {
                    $recipients[(string) $user->getId()] = [$user, false];
                }
            }

            $admins = $this->entityManager->createQuery(
                'SELECT u FROM ' . User::class . ' u WHERE u.roles LIKE :role'
            )->setParameter('role', '%ROLE_SUPER_ADMIN%')->setMaxResults(20)->getResult();
            foreach ($admins as $admin) {
                $recipients[(string) $admin->getId()] = [$admin, true];
            }

            foreach ($recipients as [$user, $isAdmin]) {
                $this->notificationService->createNotification(
                    $user,
                    self::NOTIFICATION_TYPE,
                    'Trimiterea emailurilor a fost oprita',
                    $isAdmin
                        ? sprintf('%s: %s', $org->getName(), $reason)
                        : 'Prea multe emailuri au fost respinse sau raportate ca spam. Verificati adresele clientilor si contactati-ne pentru reluare.',
                    ['organizationId' => (string) $org->getId(), 'reason' => $reason],
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not notify about the email pause: ' . $e->getMessage());
        }
    }
}
