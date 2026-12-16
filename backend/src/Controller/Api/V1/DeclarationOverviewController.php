<?php

namespace App\Controller\Api\V1;

use App\Enum\DeclarationType;
use App\Security\OrganizationContext;
use App\Security\Permission;
use App\Service\Declaration\DeclarationOverviewService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What the declarations page shows in one call: the obligations due in the next `days` days (default
 * 14) matched with the declarations in Storno, the rejected filings still open, the last SPV check,
 * the counts per state for the year and form, and one page of declarations grouped by reporting
 * period. `GET /declarations` stays as it is for the apps and API clients.
 */
#[Route('/api/v1')]
class DeclarationOverviewController extends AbstractController
{
    public const DEFAULT_PERIODS = 6;
    public const MAX_PERIODS = 24;

    public function __construct(
        private readonly OrganizationContext $organizationContext,
        private readonly DeclarationOverviewService $overview,
    ) {
    }

    // above /declarations/{uuid}, which would otherwise take "overview" for an id
    #[Route('/declarations/overview', methods: ['GET'], priority: 10)]
    public function overview(Request $request): JsonResponse
    {
        $company = $this->organizationContext->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $from = new \DateTimeImmutable('today');
        $fromParam = $request->query->get('from');
        if (is_string($fromParam) && $fromParam !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromParam);
            if (!$parsed || $parsed->format('Y-m-d') !== $fromParam) {
                return $this->json(['error' => 'from must be a date formatted YYYY-MM-DD.'], Response::HTTP_BAD_REQUEST);
            }
            $from = $parsed;
        }
        $days = $request->query->getInt('days', 14);
        if ($days < 1 || $days > 366) {
            return $this->json(['error' => 'days must be between 1 and 366.'], Response::HTTP_BAD_REQUEST);
        }

        $type = null;
        $typeParam = (string) $request->query->get('type', '');
        if ($typeParam !== '') {
            $type = DeclarationType::tryFrom(strtolower($typeParam));
            if ($type === null) {
                return $this->json(['error' => sprintf('Unknown declaration type "%s".', $typeParam)], Response::HTTP_BAD_REQUEST);
            }
        }
        $year = $request->query->getInt('year', 0);
        if ($year !== 0 && ($year < 2000 || $year > 2100)) {
            return $this->json(['error' => 'year must be between 2000 and 2100.'], Response::HTTP_BAD_REQUEST);
        }
        $state = (string) $request->query->get('state', '');
        if ($state !== '' && !isset(DeclarationOverviewService::STATE_STATUSES[$state])) {
            return $this->json(['error' => 'state must be one of: ' . implode(', ', array_keys(DeclarationOverviewService::STATE_STATUSES)) . '.'], Response::HTTP_BAD_REQUEST);
        }
        $page = max(1, $request->query->getInt('page', 1));
        $limit = min(max($request->query->getInt('limit', self::DEFAULT_PERIODS), 1), self::MAX_PERIODS);

        return $this->json($this->overview->overview($company, $from, $days, $type, $year ?: null, $state ?: null, $page, $limit));
    }
}
