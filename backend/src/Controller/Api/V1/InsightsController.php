<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Repository\ClientRepository;
use App\Repository\InvoiceRepository;
use App\Repository\SupplierRepository;
use App\Security\OrganizationContext;
use App\Security\Permission;
use App\Service\Insights\InsightsAggregator;
use App\Service\Insights\InsightsService;
use App\Service\LicenseManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Summaries an owner reads on a client, a supplier, one invoice, the month's purchases and the
 * month of each partner against its normal one (see InsightsService). All of them read the monthly summary tables.
 */
#[Route('/api/v1')]
class InsightsController extends AbstractController
{
    public function __construct(
        private readonly OrganizationContext $organizationContext,
        private readonly InsightsService $insights,
        private readonly ClientRepository $clients,
        private readonly SupplierRepository $suppliers,
        private readonly InvoiceRepository $invoices,
        private readonly LicenseManager $licenseManager,
    ) {
    }

    #[Route('/clients/{uuid}/insights', methods: ['GET'], priority: 5)]
    public function client(string $uuid): JsonResponse
    {
        $client = Uuid::isValid($uuid) ? $this->clients->find(Uuid::fromString($uuid)) : null;
        if (!$client || $client->getCompany() === null || !$this->organizationContext->ownsCompany($client->getCompany())) {
            return $this->json(['error' => 'Client not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::CLIENT_VIEW) || !$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json($this->insights->forClient($client->getCompany(), $client));
    }

    #[Route('/suppliers/{uuid}/insights', methods: ['GET'], priority: 5)]
    public function supplier(string $uuid): JsonResponse
    {
        $supplier = Uuid::isValid($uuid) ? $this->suppliers->find(Uuid::fromString($uuid)) : null;
        if (!$supplier || $supplier->getCompany() === null || !$this->organizationContext->ownsCompany($supplier->getCompany())) {
            return $this->json(['error' => 'Supplier not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::CLIENT_VIEW) || !$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json($this->insights->forSupplier($supplier->getCompany(), $supplier));
    }

    #[Route('/invoices/{uuid}/insights', methods: ['GET'], priority: 5)]
    public function invoice(string $uuid): JsonResponse
    {
        $invoice = Uuid::isValid($uuid) ? $this->invoices->find(Uuid::fromString($uuid)) : null;
        if (!$invoice || $invoice->getCompany() === null || !$this->organizationContext->ownsCompany($invoice->getCompany())) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        return $this->json($this->insights->forInvoice($invoice->getCompany(), $invoice));
    }

    #[Route('/reports/expenses', methods: ['GET'])]
    public function expenses(Request $request): JsonResponse
    {
        $company = $this->organizationContext->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::REPORT_VIEW)) {
            return $this->json(['error' => 'Permission denied'], Response::HTTP_FORBIDDEN);
        }
        if (!$this->licenseManager->canViewReports($company->getOrganization())) {
            return $this->json(['error' => 'Reports are not available on your plan.', 'code' => 'PLAN_LIMIT'], Response::HTTP_PAYMENT_REQUIRED);
        }

        $month = (string) $request->query->get('month', date('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->json(['error' => 'month must look like 2026-11.', 'code' => 'INVALID_MONTH'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->insights->expenses($company, $month));
    }

    #[Route('/reports/vs-normal', methods: ['GET'])]
    public function vsNormal(Request $request): JsonResponse
    {
        $company = $this->organizationContext->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::REPORT_VIEW)) {
            return $this->json(['error' => 'Permission denied'], Response::HTTP_FORBIDDEN);
        }
        if (!$this->licenseManager->canViewReports($company->getOrganization())) {
            return $this->json(['error' => 'Reports are not available on your plan.', 'code' => 'PLAN_LIMIT'], Response::HTTP_PAYMENT_REQUIRED);
        }

        $type = (string) $request->query->get('type', InsightsAggregator::SUPPLIER);
        if (!in_array($type, [InsightsAggregator::SUPPLIER, InsightsAggregator::CLIENT], true)) {
            return $this->json(['error' => 'type must be supplier or client.', 'code' => 'INVALID_TYPE'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $month = (string) $request->query->get('month', date('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return $this->json(['error' => 'month must look like 2026-11.', 'code' => 'INVALID_MONTH'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->insights->vsNormal($company, $type, $month));
    }
}
