<?php

namespace App\Service\Auth;

use App\Entity\ResetPassword;
use App\Entity\User;
use App\Message\SendPasswordResetMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Issues a password reset link and queues the email. Used by the public forgot-password
 * form and by the super admin.
 */
class PasswordResetSender
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
    ) {}

    public function send(User $user): void
    {
        // Only one live reset token per user
        $this->entityManager->createQueryBuilder()
            ->delete(ResetPassword::class, 'r')
            ->where('r.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();

        $token = bin2hex(random_bytes(32));
        $resetPassword = new ResetPassword();
        $resetPassword->setUser($user);
        $resetPassword->setToken($token);
        $resetPassword->setRequestedAt(new \DateTimeImmutable());
        $resetPassword->setExpiresAt(new \DateTimeImmutable('+2 hours'));

        $this->entityManager->persist($resetPassword);
        $this->entityManager->flush();

        $this->messageBus->dispatch(new SendPasswordResetMessage($user->getEmail(), $token, $user->getLocale()));
    }
}
