<?php

namespace App\Service\Export;

use App\Entity\Company;
use App\Service\LicenseManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plan check shared by every data export endpoint (CSV, accounting XML, document
 * ZIP archives). The plan list sells "Import / Export date" from Starter up, so a
 * plan without the importExport feature gets the same 402 PLAN_LIMIT refusal as
 * the import endpoints and the export download.
 */
final class ExportPlanGate
{
    public const ERROR = 'Export is not available on your plan.';

    public function __construct(
        private readonly LicenseManager $licenseManager,
    ) {}

    /** The refusal to return, or null when the company's plan includes export. */
    public function refusal(Company $company): ?JsonResponse
    {
        $org = $company->getOrganization();
        if ($org === null || $this->licenseManager->canImportExport($org)) {
            return null;
        }

        return new JsonResponse([
            'error' => self::ERROR,
            'code' => 'PLAN_LIMIT',
        ], Response::HTTP_PAYMENT_REQUIRED);
    }
}
