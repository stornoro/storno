<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\LoginHistory;
use App\Entity\User;
use App\Repository\LoginHistoryRepository;
use App\Service\Auth\LoginRecorder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * GET /api/v1/login_histories: the signed-in user's own sign-ins, newest first.
 *
 * @implements ProviderInterface<LoginHistory>
 */
final class CurrentUserLoginHistoryProvider implements ProviderInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly LoginHistoryRepository $repository,
    ) {}

    /**
     * @return list<LoginHistory>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        return $this->repository->findBy(['user' => $user], ['date' => 'DESC', 'id' => 'DESC'], LoginRecorder::KEEP_PER_USER);
    }
}
