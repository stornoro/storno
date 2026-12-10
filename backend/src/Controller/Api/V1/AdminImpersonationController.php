<?php

namespace App\Controller\Api\V1;

use App\Entity\AuditLog;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\ImpersonationContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Called with the impersonation JWT itself, whose user is the impersonated one, so it is
 * gated on the "impersonator" claim instead of ROLE_SUPER_ADMIN.
 */
class AdminImpersonationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly ImpersonationContext $impersonationContext,
    ) {}

    #[Route('/api/v1/admin/impersonation/stop', methods: ['POST'])]
    public function stop(Request $request): JsonResponse
    {
        $impersonatorId = $this->impersonationContext->getImpersonatorId();
        if ($impersonatorId === null || !Uuid::isValid($impersonatorId)) {
            return $this->json(['error' => 'Not an impersonation session.'], Response::HTTP_FORBIDDEN);
        }

        /** @var User $target */
        $target = $this->getUser();
        $admin = $this->userRepository->find(Uuid::fromString($impersonatorId));

        $auditLog = new AuditLog();
        $auditLog->setAction('impersonate_stop');
        $auditLog->setEntityType('User');
        $auditLog->setEntityId((string) $target->getId());
        $auditLog->setChanges([
            'adminId' => $impersonatorId,
            'adminEmail' => $admin?->getEmail(),
            'targetEmail' => $target->getEmail(),
        ]);
        $auditLog->setUser($admin);
        $auditLog->setIpAddress($request->getClientIp());
        $auditLog->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 500));
        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();

        // The JWT itself cannot be revoked; the client drops it and goes back to the admin token.
        return $this->json([
            'stopped' => true,
            'adminId' => $impersonatorId,
            'targetId' => (string) $target->getId(),
        ]);
    }
}
