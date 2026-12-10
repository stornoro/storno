<?php

namespace App\Controller\Api\V1;

use App\Constants\Pagination;
use App\Service\AdminHealthService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Read-only platform health for the super admin: ANAF connections, failing documents, the
 * failed message queue and failed background jobs, across every customer.
 */
#[Route('/api/v1/admin/health')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class AdminHealthController extends AbstractController
{
    public function __construct(
        private readonly AdminHealthService $healthService,
    ) {}

    #[Route('/summary', methods: ['GET'])]
    public function summary(): JsonResponse
    {
        return $this->json($this->healthService->summary());
    }

    #[Route('/anaf', methods: ['GET'])]
    public function anaf(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));
        $days = $this->days($request, AdminHealthService::ANAF_WINDOW_DAYS);

        $problem = $request->query->get('problem');
        $problem = $problem === '' ? null : $problem;
        if ($problem !== null && !in_array($problem, AdminHealthService::PROBLEMS, true)) {
            return $this->json([
                'error' => 'Unknown problem. Allowed: ' . implode(', ', AdminHealthService::PROBLEMS) . '.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $search = trim((string) $request->query->get('search', ''));
        $result = $this->healthService->anafCompanies($page, $limit, $days, $problem, $search !== '' ? $search : null);

        return $this->json([
            'data' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'limit' => $limit,
            'days' => $days,
            'problem' => $problem,
        ]);
    }

    #[Route('/anaf/{companyId}', methods: ['GET'])]
    public function anafCompany(string $companyId, Request $request): JsonResponse
    {
        if (!Uuid::isValid($companyId)) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        $days = $this->days($request, AdminHealthService::ANAF_WINDOW_DAYS);
        $detail = $this->healthService->anafCompanyDetail(Uuid::fromString($companyId)->toRfc4122(), $days);
        if ($detail === null) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($detail);
    }

    #[Route('/queue', methods: ['GET'])]
    public function queue(): JsonResponse
    {
        return $this->json($this->healthService->queue());
    }

    #[Route('/failures', methods: ['GET'])]
    public function failures(Request $request): JsonResponse
    {
        $kind = (string) $request->query->get('kind', '');
        if (!in_array($kind, AdminHealthService::FAILURE_KINDS, true)) {
            return $this->json([
                'error' => 'Parameter "kind" is required. Allowed: ' . implode(', ', AdminHealthService::FAILURE_KINDS) . '.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $page = max(1, $request->query->getInt('page', 1));
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));
        $days = $this->days($request, AdminHealthService::FAILURES_WINDOW_DAYS);

        $result = $this->healthService->failures($kind, $days, $page, $limit);

        return $this->json([
            'data' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'limit' => $limit,
            'days' => $days,
            'kind' => $kind,
        ]);
    }

    private function days(Request $request, int $default): int
    {
        $days = $request->query->getInt('days', $default);

        return $days < 1 ? $default : min($days, AdminHealthService::MAX_WINDOW_DAYS);
    }
}
