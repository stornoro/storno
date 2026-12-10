<?php

namespace App\Service\Auth;

use App\Entity\LoginHistory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Records a completed sign-in: the user's lastConnectedAt and a login_history row.
 * Called wherever a session JWT is handed out after a real sign-in, never on refresh.
 */
class LoginRecorder
{
    public const KEEP_PER_USER = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function record(User $user, ?Request $request): void
    {
        $now = new \DateTime();
        $user->setLastConnectedAt(\DateTimeImmutable::createFromMutable($now));

        $entry = (new LoginHistory())
            ->setUser($user)
            ->setDate($now)
            ->setDevice(mb_substr((string) ($request?->headers->get('User-Agent') ?: 'unknown'), 0, 255))
            ->setIpAddress((string) ($request?->getClientIp() ?? ''));

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        $this->trim($user);
    }

    private function trim(User $user): void
    {
        $connection = $this->entityManager->getConnection();
        $userId = (string) $user->getId();

        // Ids are UUIDv7, so they order like the date and break ties between same-second rows.
        $stale = $connection->fetchFirstColumn(
            'SELECT id FROM login_history WHERE user_id = ? ORDER BY `date` DESC, id DESC LIMIT 1000 OFFSET ' . self::KEEP_PER_USER,
            [$userId],
        );

        if ($stale !== []) {
            $connection->executeStatement(
                'DELETE FROM login_history WHERE id IN (?)',
                [$stale],
                [\Doctrine\DBAL\ArrayParameterType::STRING],
            );
        }
    }
}
