<?php

namespace App\Controller\Api\V1;

use App\Entity\AuditLog;
use App\Entity\EmailSuppression;
use App\Entity\User;
use App\Repository\EmailSuppressionRepository;
use App\Service\EmailSuppressionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * The addresses the platform sender no longer writes to. An administrator can look one
 * up, add one by hand, or take one off when the mailbox works again.
 */
#[Route('/api/v1/admin/email-suppressions')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class AdminEmailSuppressionController extends AbstractController
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function __construct(
        private readonly EmailSuppressionRepository $repository,
        private readonly EmailSuppressionService $suppressionService,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $limit = min(100, max(1, $request->query->getInt('limit', 50)));
        $search = trim((string) $request->query->get('search', ''));

        $result = $this->repository->findPaginated($page, $limit, $search !== '' ? $search : null);

        return $this->json([
            'data' => array_map(self::serialize(...), $result['data']),
            'total' => $result['total'],
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $email = \is_array($data) ? trim((string) ($data['email'] ?? '')) : '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => 'Valid email address required.'], Response::HTTP_BAD_REQUEST);
        }

        $existing = $this->repository->findOneByEmail($email);
        if ($existing) {
            return $this->json(self::serialize($existing));
        }

        $suppression = $this->suppressionService->suppress(
            $email,
            EmailSuppression::REASON_MANUAL,
            null,
            \is_string($data['detail'] ?? null) ? $data['detail'] : null,
        );
        $this->audit($request, 'admin.email_suppression_add', $suppression);
        $this->entityManager->flush();

        return $this->json(self::serialize($suppression), Response::HTTP_CREATED);
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => self::UUID])]
    public function delete(string $id, Request $request): JsonResponse
    {
        $suppression = $this->repository->find(Uuid::fromString($id));
        if (!$suppression) {
            return $this->json(['error' => 'Suppression not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->audit($request, 'admin.email_suppression_remove', $suppression);
        $this->entityManager->remove($suppression);
        $this->entityManager->flush();

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }

    private function audit(Request $request, string $action, EmailSuppression $suppression): void
    {
        /** @var User $admin */
        $admin = $this->getUser();

        $log = new AuditLog();
        $log->setAction($action);
        $log->setEntityType('EmailSuppression');
        $log->setEntityId((string) $suppression->getId());
        $log->setChanges([
            'email' => $suppression->getEmail(),
            'reason' => $suppression->getReason(),
            'adminId' => (string) $admin->getId(),
            'adminEmail' => $admin->getEmail(),
        ]);
        $log->setUser($admin);
        $log->setIpAddress($request->getClientIp());
        $log->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 500));
        $this->entityManager->persist($log);
    }

    private static function serialize(EmailSuppression $suppression): array
    {
        return [
            'id' => (string) $suppression->getId(),
            'email' => $suppression->getEmail(),
            'reason' => $suppression->getReason(),
            'detail' => $suppression->getDetail(),
            'emailLogId' => $suppression->getEmailLogId() ? (string) $suppression->getEmailLogId() : null,
            'createdAt' => $suppression->getCreatedAt()->format('c'),
        ];
    }
}
