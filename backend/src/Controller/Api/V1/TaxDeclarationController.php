<?php

namespace App\Controller\Api\V1;

use App\Http\SafeError;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationStatus;
use App\Enum\DeclarationType;
use App\Manager\TaxDeclarationManager;
use App\Message\Declaration\CheckDeclarationStatusMessage;
use App\Repository\TaxDeclarationRepository;
use App\Security\OrganizationContext;
use App\Security\Permission;
use App\Constants\Pagination;
use App\Service\Anaf\AnafTokenResolver;
use App\Service\Declaration\AnafDeclarationClient;
use App\Service\Declaration\AnafWebFormPdfService;
use App\Service\Declaration\DeclarationPdfService;
use App\Service\Declaration\DeclarationValidator;
use App\Service\Declaration\DukIntegratorService;
use App\Service\Declaration\DukUnavailableException;
use App\Service\LicenseManager;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1')]
class TaxDeclarationController extends AbstractController
{
    /** ANAF declarations portal (e-guvernare) upload form, certificate over mTLS. */
    public const WAS6DUS_SESSION_URL = 'https://decl.anaf.mfinante.gov.ro/WAS6DUS/';
    public const WAS6DUS_UPLOAD_URL = 'https://decl.anaf.mfinante.gov.ro/WAS6DUS/displayFile.do';

    public function __construct(
        private readonly \App\Service\Declaration\PdfEmbeddedXmlExtractor $pdfXml,
        private readonly TaxDeclarationManager $manager,
        private readonly DeclarationPdfService $declarationPdf,
        private readonly AnafWebFormPdfService $webFormPdf,
        private readonly OrganizationContext $organizationContext,
        private readonly FilesystemOperator $defaultStorage,
        private readonly AnafTokenResolver $anafTokenResolver,
        private readonly MessageBusInterface $messageBus,
        private readonly EntityManagerInterface $entityManager,
        private readonly TaxDeclarationRepository $declarationRepository,
        private readonly AnafDeclarationClient $anafClient,
        private readonly DukIntegratorService $dukIntegrator,
        private readonly LicenseManager $licenseManager,
        private readonly \App\Service\Spv\SpvDocumentIngestionService $spvIngestion,
        private readonly DeclarationValidator $declarationValidator,
        private readonly \App\Service\Declaration\DeclarationFilingQueue $filingQueue,
    ) {}

    /**
     * Validate an arbitrary declaration XML with ANAF's DUKIntegrator validators
     * (same behaviour as the public endpoint, but under the account's limits).
     */
    #[Route('/declarations/validate-xml', methods: ['POST'])]
    public function validateXml(Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $content = $request->getContent();
        if (strlen($content) > 4 * 1024 * 1024) {
            return $this->json(['error' => 'File too large (max 4 MB).', 'code' => 'PAYLOAD_TOO_LARGE'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (str_contains((string) $request->headers->get('Content-Type'), 'json')) {
            $payload = json_decode($content, true);
            $xml = is_array($payload) && is_string($payload['xml'] ?? null) ? $payload['xml'] : '';
            $type = is_array($payload) && is_string($payload['type'] ?? null) ? $payload['type'] : null;
        } else {
            $xml = $content;
            $type = $request->query->get('type');
        }
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($xml === '' || $xml[0] !== '<') {
            return $this->json(['error' => 'Body is not an XML document.', 'code' => 'INVALID_XML'], Response::HTTP_BAD_REQUEST);
        }
        $type = $type ? strtoupper(trim((string) $type)) : $this->declarationValidator->inferType($xml);
        if ($type === null || !preg_match('/^[A-Z]\d{2,4}[A-Z]?$/', $type)) {
            return $this->json(['error' => 'Could not infer the form; send "type" (e.g. D212, C168).', 'code' => 'UNKNOWN_TYPE'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            return $this->json($this->declarationValidator->validate($xml, $type)->toArray(includeXml: true));
        } catch (DukUnavailableException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => 'VALIDATOR_UNAVAILABLE'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    #[Route('/declarations', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $filters = $request->query->all();
        $page = $request->query->getInt('page', 1);
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));

        $result = $this->manager->listByCompany($company, $filters, $page, $limit);

        return $this->json($result, context: ['groups' => ['declaration:list']]);
    }

    #[Route('/declarations/{uuid}', methods: ['GET'])]
    public function show(string $uuid): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($declaration, context: ['groups' => ['declaration:detail']]);
    }

    #[Route('/declarations', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        if (!$data || empty($data['type']) || empty($data['year']) || empty($data['month'])) {
            return $this->json(['error' => 'Missing required fields: type, year, month.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $declaration = $this->manager->create($company, $data, $user);

            return $this->json($declaration, Response::HTTP_CREATED, context: ['groups' => ['declaration:detail']]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/{uuid}', methods: ['PATCH'])]
    public function update(string $uuid, Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        try {
            $declaration = $this->manager->update($declaration, $data);

            return $this->json($declaration, context: ['groups' => ['declaration:detail']]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/{uuid}', methods: ['DELETE'])]
    public function delete(string $uuid): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();

        try {
            $this->manager->delete($declaration, $user);

            return $this->json(null, Response::HTTP_NO_CONTENT);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/bulk-delete', methods: ['POST'])]
    public function bulkDelete(Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (empty($ids) || !is_array($ids)) {
            return $this->json(['error' => 'Missing required field: ids (non-empty array)'], Response::HTTP_BAD_REQUEST);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        $deleted = 0;

        foreach ($ids as $uuid) {
            $declaration = $this->manager->find($uuid);
            if ($declaration && $this->organizationContext->ownsCompany($declaration->getCompany())) {
                $this->manager->delete($declaration, $user);
                $deleted++;
            }
        }

        return $this->json(['deleted' => $deleted]);
    }

    #[Route('/declarations/upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $request->files->get('file');
        if (!$file) {
            return $this->json(['error' => 'No file uploaded.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $content = (string) file_get_contents($file->getPathname());
            $isPdf = str_starts_with($content, '%PDF') || strtolower((string) $file->getClientOriginalExtension()) === 'pdf';
            if ($isPdf) {
                // a declaration PDF from another program (SAGA, ANAF's own form): the XML travels inside it
                $xmlContent = $this->pdfXml->extract($content);
                if ($xmlContent === null) {
                    return $this->json(['error' => 'PDF-ul nu conține o declarație ANAF (niciun XML atașat sau formular XFA).', 'code' => 'NO_DECLARATION_XML'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $declaration = $this->manager->createFromXml($company, $xmlContent, $user, 'pdf_upload');
                $uploadedPath = sprintf('declarations/%s/%s/%s_uploaded.pdf', $company->getId(), $declaration->getType()->value, $declaration->getId());
                $this->defaultStorage->write($uploadedPath, $content);
                $declaration->setMetadata(array_merge($declaration->getMetadata() ?? [], ['uploadedPdfPath' => $uploadedPath, 'uploadedFileName' => $file->getClientOriginalName()]));
                $this->entityManager->flush();
            } else {
                $declaration = $this->manager->createFromXml($company, $content, $user);
            }

            return $this->json($declaration, Response::HTTP_CREATED, context: ['groups' => ['declaration:detail']]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/bulk-submit', methods: ['POST'])]
    public function bulkSubmit(Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (empty($ids) || !is_array($ids)) {
            return $this->json(['error' => 'Missing required field: ids (array of UUIDs).'], Response::HTTP_BAD_REQUEST);
        }

        $declarations = [];
        foreach ($ids as $id) {
            $declaration = $this->manager->find($id);
            if ($declaration && $this->organizationContext->ownsCompany($declaration->getCompany())) {
                $declarations[] = $declaration;
            }
        }

        $count = $this->manager->bulkSubmit($declarations);

        return $this->json(['submitted' => $count]);
    }

    #[Route('/declarations/{uuid}/recalculate', methods: ['POST'])]
    public function recalculate(string $uuid): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $declaration = $this->manager->recalculate($declaration);

            return $this->json($declaration, context: ['groups' => ['declaration:detail']]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/{uuid}/validate', methods: ['POST'])]
    public function validateDeclaration(string $uuid): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $declaration = $this->manager->validate($declaration);

            // Generate and store PDF after successful validation
            $company = $declaration->getCompany();
            try {
                $xml = $this->manager->generateXml($declaration);

                // Store XML
                $xmlPath = sprintf(
                    'declarations/%s/%s/%s.xml',
                    $company->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($xmlPath, $xml);
                $declaration->setXmlPath($xmlPath);

                // Generate unsigned PDF via DUKIntegrator (with the attachment zip when the form carries files, e.g. C168)
                $attachments = [];
                foreach (is_array($declaration->getData()['attachments'] ?? null) ? $declaration->getData()['attachments'] : [] as $i => $a) {
                    $bin = is_array($a) && is_string($a['contentBase64'] ?? null) ? base64_decode($a['contentBase64'], true) : false;
                    if ($bin !== false && $bin !== '') {
                        $attachments[] = ['name' => (string) ($a['name'] ?? ('document-' . ($i + 1) . '.pdf')), 'content' => $bin];
                    }
                }
                // A form ANAF moved to its web application is rendered there; the downloadable
                // validator still carries the previous shape of that campaign.
                $pdfBinary = $this->webFormPdf->handles($declaration->getType()->value, $declaration->getYear())
                    ? $this->webFormPdf->render($declaration->getType()->value, $xml)
                    : ($attachments !== [] || $this->declarationPdf->requiresAttachment($declaration->getType()->value)
                        ? $this->declarationPdf->render($declaration->getType()->value, $xml, $attachments)
                        : $this->dukIntegrator->generatePdf($xml, $declaration->getType()->value));

                $pdfPath = sprintf(
                    'declarations/%s/%s/%s.pdf',
                    $company->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($pdfPath, $pdfBinary);
                $declaration->setPdfPath($pdfPath);
                $this->entityManager->flush();
            } catch (\Throwable) {
                // PDF generation is best-effort during validation — don't fail the whole validate
            }

            return $this->json($declaration, context: ['groups' => ['declaration:detail']]);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->json(['error' => SafeError::message($e)], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/{uuid}/submit', methods: ['POST'])]
    public function submitDeclaration(string $uuid): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->manager->submit($declaration);

            // Queued for the local agent: say whether one is listening, so an API or MCP caller
            // knows the filing will happen on its own or needs the agent started.
            $payload = json_decode($this->json($declaration, context: ['groups' => ['declaration:detail']])->getContent(), true);
            $polled = $this->filingQueue->lastPolledAt($declaration->getCompany());
            $payload['filing'] = [
                'queued' => true,
                'agentListening' => $this->filingQueue->agentListening($declaration->getCompany()),
                'agentLastSeenAt' => $polled?->format(DATE_ATOM),
                'note' => 'ANAF accepta declaratii doar cu certificatul calificat, prin agentul Storno. Agentul cu monitorizarea pornita o depune in cel mult 15 minute; la erori de server ANAF o retrimite automat.',
            ];

            return new JsonResponse($payload);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/{uuid}/xml', methods: ['GET'])]
    public function downloadXml(string $uuid): Response
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        // If XML was already stored, serve from storage
        if ($declaration->getXmlPath() && $this->defaultStorage->fileExists($declaration->getXmlPath())) {
            $content = $this->defaultStorage->read($declaration->getXmlPath());
        } else {
            // Generate on the fly
            try {
                $content = $this->manager->generateXml($declaration);
            } catch (\InvalidArgumentException $e) {
                return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
            }
        }

        $filename = sprintf('%s_%d_%02d.xml', $declaration->getType()->value, $declaration->getYear(), $declaration->getMonth());

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }

    #[Route('/declarations/{uuid}/pdf', methods: ['GET'])]
    public function downloadPdf(string $uuid, Request $request): Response
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        $org = $declaration->getCompany()?->getOrganization();
        if ($org && !$this->licenseManager->canGeneratePdf($org)) {
            return $this->json([
                'error' => 'PDF generation is not available on your plan.',
                'code' => 'PLAN_LIMIT',
            ], Response::HTTP_PAYMENT_REQUIRED);
        }
        // The PDF ANAF accepts (DUKIntegrator's rendering with the XML embedded, plus the attachment
        // zip where required) is produced on demand, so a person can download it and upload it in
        // SPV by hand — no agent, no certificate on this computer needed. Refreshed while still a draft.
        $refresh = $request->query->getBoolean('refresh') || !$declaration->getPdfPath() || !$this->defaultStorage->fileExists($declaration->getPdfPath());
        if ($refresh && in_array($declaration->getStatus(), [DeclarationStatus::DRAFT, DeclarationStatus::VALIDATED, DeclarationStatus::REJECTED, DeclarationStatus::ERROR], true)) {
            try {
                $xml = $this->manager->generateXml($declaration);
                $attachments = [];
                foreach (is_array($declaration->getData()['attachments'] ?? null) ? $declaration->getData()['attachments'] : [] as $i => $a) {
                    $bin = is_array($a) && is_string($a['contentBase64'] ?? null) ? base64_decode($a['contentBase64'], true) : false;
                    if ($bin !== false && $bin !== '') {
                        $attachments[] = ['name' => (string) ($a['name'] ?? ('document-' . ($i + 1) . '.pdf')), 'content' => $bin];
                    }
                }
                $pdfBinary = $this->webFormPdf->handles($declaration->getType()->value, $declaration->getYear())
                    ? $this->webFormPdf->render($declaration->getType()->value, $xml)
                    : $this->declarationPdf->render($declaration->getType()->value, $xml, $attachments);
                $company = $declaration->getCompany();
                $xmlPath = sprintf('declarations/%s/%s/%s.xml', $company->getId(), $declaration->getType()->value, $declaration->getId());
                $pdfPath = sprintf('declarations/%s/%s/%s.pdf', $company->getId(), $declaration->getType()->value, $declaration->getId());
                $this->defaultStorage->write($xmlPath, $xml);
                $this->defaultStorage->write($pdfPath, $pdfBinary);
                $declaration->setXmlPath($xmlPath)->setPdfPath($pdfPath);
                $this->entityManager->flush();
            } catch (DukUnavailableException $e) {
                return $this->json(['error' => $e->getMessage(), 'code' => 'VALIDATOR_UNAVAILABLE'], Response::HTTP_SERVICE_UNAVAILABLE);
            } catch (\InvalidArgumentException $e) {
                return $this->json(['error' => $e->getMessage(), 'code' => 'VALIDATION_FAILED'], Response::HTTP_UNPROCESSABLE_ENTITY);
            } catch (\Throwable $e) {
                return $this->json(['error' => 'PDF-ul nu a putut fi generat: ' . SafeError::message($e), 'code' => 'PDF_FAILED'], Response::HTTP_BAD_GATEWAY);
            }
        }
        if (!$declaration->getPdfPath() || !$this->defaultStorage->fileExists($declaration->getPdfPath())) {
            return $this->json(['error' => 'PDF not available. Validate or prepare the declaration first.'], Response::HTTP_NOT_FOUND);
        }

        $content = $this->defaultStorage->read($declaration->getPdfPath());
        $filename = sprintf('%s_%d_%02d.pdf', $declaration->getType()->value, $declaration->getYear(), $declaration->getMonth());
        $disposition = $request->query->getBoolean('inline') ? 'inline' : 'attachment';

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $disposition, $filename),
        ]);
    }

    #[Route('/declarations/{uuid}/recipisa', methods: ['GET'])]
    public function downloadRecipisa(string $uuid): Response
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$declaration->getRecipisaPath() || !$this->defaultStorage->fileExists($declaration->getRecipisaPath())) {
            return $this->json(['error' => 'Recipisa not available.'], Response::HTTP_NOT_FOUND);
        }

        $content = $this->defaultStorage->read($declaration->getRecipisaPath());
        $filename = sprintf('%s_%d_%02d_recipisa.pdf', $declaration->getType()->value, $declaration->getYear(), $declaration->getMonth());

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }

    #[Route('/declarations/sync', methods: ['POST'])]
    public function sync(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        // ANAF SPVWS2 accepts only the qualified certificate (mTLS); the OAuth
        // token is rejected, so a server-side sync can never succeed. Point the
        // caller at the agent flow instead of queueing a job that will fail.
        return $this->agentRequired('sync-prepare', 'sync-agent-result');
    }

    #[Route('/declarations/refresh-statuses', methods: ['POST'])]
    public function refreshStatuses(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        return $this->agentRequired('refresh-prepare', 'refresh-agent-result');
    }

    private function agentRequired(string $prepare, string $result): JsonResponse
    {
        return $this->json([
            'error' => 'Declaratiile si mesajele SPV se pot prelua doar cu certificatul digital calificat, prin agentul local Storno. Porneste agentul si foloseste sincronizarea din aplicatie.',
            'code' => 'AGENT_REQUIRED',
            'hint' => sprintf('Use the agent flow: POST /api/v1/declarations/%s, then relay ANAF\'s answer to POST /api/v1/declarations/%s. See https://docs.storno.ro/agent', $prepare, $result),
        ], Response::HTTP_CONFLICT);
    }

    #[Route('/declarations/{uuid}/prepare', methods: ['GET'])]
    public function prepare(string $uuid, Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        // Guard: do not prepare accepted/processing/submitted declarations
        if (in_array($declaration->getStatus(), [DeclarationStatus::ACCEPTED, DeclarationStatus::PROCESSING, DeclarationStatus::SUBMITTED], true)) {
            return $this->json(['error' => 'Cannot prepare a declaration with status: ' . $declaration->getStatus()->value . '.'], Response::HTTP_BAD_REQUEST);
        }

        $company = $declaration->getCompany();
        $operation = $request->query->get('operation', 'submit');

        // ANAF processes one C168 per landlord and period at a time (rule R_MULTI_C168, learned from a real rejection):
        // a second upload while another is still in processing is refused outright.
        if ($operation === 'submit' && $declaration->getType() === DeclarationType::C168) {
            foreach ($this->entityManager->getRepository(TaxDeclaration::class)->findBy(['company' => $company, 'type' => DeclarationType::C168]) as $other) {
                if ($other !== $declaration && in_array($other->getStatus(), [DeclarationStatus::SUBMITTED, DeclarationStatus::PROCESSING], true)) {
                    return $this->json([
                        'error' => sprintf('O altă C168 (index %s) este încă în prelucrare la ANAF. ANAF respinge a doua cerere pe aceeași perioadă (R_MULTI_C168): așteaptă recipisa ei, apoi depune.', $other->getAnafUploadId() ?? '—'),
                        'code' => 'C168_IN_PROCESSING',
                        'otherDeclarationId' => (string) $other->getId(),
                    ], Response::HTTP_CONFLICT);
                }
            }
        }

        try {
            // Resolve ANAF Bearer token
            // The e-guvernare upload runs on the certificate (mTLS); the OAuth token only serves the SPV listing operations.
            $anafToken = $this->anafTokenResolver->resolveEntity($company);
            if ($anafToken === null && $operation !== 'submit') {
                return $this->json(['error' => 'No valid ANAF token available for this company.'], Response::HTTP_BAD_REQUEST);
            }

            $cif = (string) $company->getCif();
            $type = strtoupper($declaration->getType()->value);
            $baseUrl = 'https://webserviced.anaf.ro/SPVWS2/rest';

            if ($operation === 'submit') {
                $xml = $this->manager->generateXml($declaration);

                // Store XML
                $xmlPath = sprintf(
                    'declarations/%s/%s/%s.xml',
                    $company->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($xmlPath, $xml);
                $declaration->setXmlPath($xmlPath);

                // Generate unsigned PDF via DUKIntegrator, with the attachment zip when the form
                // carries files (C168 needs the scanned contract; DUK refuses to render it without the zip)
                $attachments = [];
                foreach (is_array($declaration->getData()['attachments'] ?? null) ? $declaration->getData()['attachments'] : [] as $i => $a) {
                    $bin = is_array($a) && is_string($a['contentBase64'] ?? null) ? base64_decode($a['contentBase64'], true) : false;
                    if ($bin !== false && $bin !== '') {
                        $attachments[] = ['name' => (string) ($a['name'] ?? ('document-' . ($i + 1) . '.pdf')), 'content' => $bin];
                    }
                }
                // A form ANAF moved to its web application is rendered there; the downloadable
                // validator still carries the previous shape of that campaign.
                $pdfBinary = $this->webFormPdf->handles($declaration->getType()->value, $declaration->getYear())
                    ? $this->webFormPdf->render($declaration->getType()->value, $xml)
                    : ($attachments !== [] || $this->declarationPdf->requiresAttachment($declaration->getType()->value)
                        ? $this->declarationPdf->render($declaration->getType()->value, $xml, $attachments)
                        : $this->dukIntegrator->generatePdf($xml, $declaration->getType()->value));

                // Store PDF
                $pdfPath = sprintf(
                    'declarations/%s/%s/%s.pdf',
                    $company->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($pdfPath, $pdfBinary);
                $declaration->setPdfPath($pdfPath);
                $this->entityManager->flush();

                // Declarations are filed on the e-guvernare declarations portal (WAS6DUS):
                // signed PDF as multipart field "linkdoc", authenticated with the qualified
                // certificate over mTLS. SPVWS2 /cerere is the report-request endpoint and
                // never accepted uploads. The answer is HTML containing "Indexul este <n>".
                return $this->json([
                    'pdfBase64' => base64_encode($pdfBinary),
                    'anafUrl' => self::WAS6DUS_UPLOAD_URL,
                    'uploadMode' => 'multipart',
                    'uploadField' => 'linkdoc',
                    'fileName' => sprintf('%s_%s_%s.pdf', $type, $cif, substr((string) $declaration->getId(), 0, 8)),
                    'sessionUrl' => self::WAS6DUS_SESSION_URL,
                    'anafToken' => $anafToken?->getToken(),
                    'declarationType' => $type,
                    'cif' => $cif,
                ]);
            } elseif ($operation === 'listMessages') {
                return $this->json([
                    'anafUrl' => $baseUrl . '/listaMesaje?zile=60',
                    'anafToken' => $anafToken->getToken(),
                    'declarationType' => $type,
                    'cif' => $cif,
                ]);
            } elseif ($operation === 'download') {
                $downloadId = $request->query->get('downloadId');
                if (!$downloadId) {
                    return $this->json(['error' => 'Missing downloadId parameter.'], Response::HTTP_BAD_REQUEST);
                }

                return $this->json([
                    'anafUrl' => $baseUrl . '/descarcare?id=' . $downloadId,
                    'anafToken' => $anafToken->getToken(),
                    'declarationType' => $type,
                    'cif' => $cif,
                ]);
            }

            return $this->json(['error' => 'Invalid operation. Use: submit, listMessages, or download.'], Response::HTTP_BAD_REQUEST);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/declarations/batch-prepare', methods: ['POST'])]
    public function batchPrepare(Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (empty($ids) || !is_array($ids)) {
            return $this->json(['error' => 'Missing required field: ids (array of UUIDs).'], Response::HTTP_BAD_REQUEST);
        }

        $items = [];
        $errors = [];
        $resolvedToken = null;
        $resolvedCompany = null;

        foreach ($ids as $id) {
            $declaration = $this->manager->find($id);
            if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
                $errors[] = ['declarationId' => $id, 'error' => 'Declaration not found.'];
                continue;
            }

            $company = $declaration->getCompany();

            // All declarations must belong to same company
            if ($resolvedCompany === null) {
                $resolvedCompany = $company;
                try {
                    $resolvedToken = $this->anafTokenResolver->resolveEntity($company);
                    if ($resolvedToken === null) {
                        return $this->json(['error' => 'No valid ANAF token available for this company.'], Response::HTTP_BAD_REQUEST);
                    }
                } catch (\Exception $e) {
                    return $this->json(['error' => 'Failed to resolve ANAF token: ' . SafeError::message($e)], Response::HTTP_BAD_REQUEST);
                }
            } elseif ((string) $company->getId() !== (string) $resolvedCompany->getId()) {
                $errors[] = ['declarationId' => $id, 'error' => 'All declarations must belong to the same company.'];
                continue;
            }

            // draft, validated, queued for the agent, or failed earlier
            if (!in_array($declaration->getStatus(), [DeclarationStatus::DRAFT, DeclarationStatus::VALIDATED, DeclarationStatus::QUEUED, DeclarationStatus::ERROR], true)) {
                $errors[] = ['declarationId' => $id, 'error' => 'Declaration status must be draft, validated, queued or error.'];
                continue;
            }

            try {
                $xml = $this->manager->generateXml($declaration);

                // Store XML
                $xmlPath = sprintf(
                    'declarations/%s/%s/%s.xml',
                    $company->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($xmlPath, $xml);
                $declaration->setXmlPath($xmlPath);

                // Generate unsigned PDF via DUKIntegrator, with the attachment zip when the form
                // carries files (C168 needs the scanned contract; DUK refuses to render it without the zip)
                $attachments = [];
                foreach (is_array($declaration->getData()['attachments'] ?? null) ? $declaration->getData()['attachments'] : [] as $i => $a) {
                    $bin = is_array($a) && is_string($a['contentBase64'] ?? null) ? base64_decode($a['contentBase64'], true) : false;
                    if ($bin !== false && $bin !== '') {
                        $attachments[] = ['name' => (string) ($a['name'] ?? ('document-' . ($i + 1) . '.pdf')), 'content' => $bin];
                    }
                }
                // A form ANAF moved to its web application is rendered there; the downloadable
                // validator still carries the previous shape of that campaign.
                $pdfBinary = $this->webFormPdf->handles($declaration->getType()->value, $declaration->getYear())
                    ? $this->webFormPdf->render($declaration->getType()->value, $xml)
                    : ($attachments !== [] || $this->declarationPdf->requiresAttachment($declaration->getType()->value)
                        ? $this->declarationPdf->render($declaration->getType()->value, $xml, $attachments)
                        : $this->dukIntegrator->generatePdf($xml, $declaration->getType()->value));

                // Store PDF
                $pdfPath = sprintf(
                    'declarations/%s/%s/%s.pdf',
                    $company->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($pdfPath, $pdfBinary);
                $declaration->setPdfPath($pdfPath);

                $cif = (string) $company->getCif();
                $type = strtoupper($declaration->getType()->value);
                $baseUrl = 'https://webserviced.anaf.ro/SPVWS2/rest';

                $items[] = [
                    'declarationId' => (string) $declaration->getId(),
                    'pdfBase64' => base64_encode($pdfBinary),
                    'anafUrl' => $baseUrl . '/cerere?tip=' . $type . '&cui=' . $cif,
                    'anafToken' => $resolvedToken->getToken(),
                    'declarationType' => $type,
                    'cif' => $cif,
                ];
            } catch (\Exception $e) {
                $errors[] = ['declarationId' => $id, 'error' => SafeError::message($e)];
            }
        }

        $this->entityManager->flush();

        return $this->json(['items' => $items, 'errors' => $errors]);
    }

    #[Route('/declarations/batch-validate', methods: ['POST'])]
    public function batchValidate(Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (empty($ids) || !is_array($ids)) {
            return $this->json(['error' => 'Missing required field: ids (array of UUIDs).'], Response::HTTP_BAD_REQUEST);
        }

        $validated = 0;
        $errors = [];

        foreach ($ids as $id) {
            $declaration = $this->manager->find($id);
            if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
                $errors[] = ['id' => $id, 'error' => 'Declaration not found.'];
                continue;
            }

            if ($declaration->getStatus() !== DeclarationStatus::DRAFT) {
                $errors[] = ['id' => $id, 'error' => 'Only draft declarations can be validated. Current status: ' . $declaration->getStatus()->value . '.'];
                continue;
            }

            try {
                $this->manager->validate($declaration);
                $validated++;
            } catch (\Exception $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        return $this->json(['validated' => $validated, 'errors' => $errors]);
    }

    #[Route('/declarations/batch-agent-result', methods: ['POST'])]
    public function batchAgentResult(Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $results = $data['results'] ?? [];

        if (empty($results) || !is_array($results)) {
            return $this->json(['error' => 'Missing required field: results (array).'], Response::HTTP_BAD_REQUEST);
        }

        $processed = 0;
        $errors = [];

        foreach ($results as $result) {
            $declarationId = $result['declarationId'] ?? null;
            if (!$declarationId) {
                $errors[] = ['declarationId' => null, 'error' => 'Missing declarationId.'];
                continue;
            }

            $declaration = $this->manager->find($declarationId);
            if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
                $errors[] = ['declarationId' => $declarationId, 'error' => 'Declaration not found.'];
                continue;
            }

            $outcome = $this->applyAgentResult($declaration, $result);
            if ($outcome !== null) {
                $errors[] = ['declarationId' => $declarationId, 'error' => $outcome];
                continue;
            }

            $processed++;
        }

        return $this->json(['processed' => $processed, 'errors' => $errors]);
    }

    /**
     * Declarations the local agent should file now for the company in X-Company: queued from the
     * API, MCP or web, or queued again after an ANAF server error. The agent's monitor asks every
     * 15 minutes, then calls prepare, files with the certificate and posts agent-result.
     */
    #[Route('/declarations/agent-queue', methods: ['GET'], priority: 5)]
    public function agentQueue(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $this->filingQueue->markPolled($company);

        return $this->json(['declarations' => array_map(static fn (TaxDeclaration $d): array => [
            'id' => (string) $d->getId(),
            'type' => $d->getType()->value,
            'year' => $d->getYear(),
            'month' => $d->getMonth(),
            'attempt' => $d->getSubmitAttempts(),
        ], $this->filingQueue->due($company))]);
    }

    /**
     * Applies what the agent got back from the ANAF portal: an index moves the declaration to
     * processing, an ANAF server error queues it again (see DeclarationFilingQueue), anything
     * else is an error a retry would not fix. Returns null on success, else a short error for
     * the batch answer.
     *
     * @param array<string, mixed> $data statusCode + body from the upload, or error when the agent got no answer
     */
    private function applyAgentResult(TaxDeclaration $declaration, array $data): ?string
    {
        $statusCode = isset($data['statusCode']) ? (int) $data['statusCode'] : null;
        $body = is_string($data['body'] ?? null) ? $data['body'] : '';
        $agentError = is_string($data['error'] ?? null) ? $data['error'] : null;
        $outcome = \App\Service\Declaration\AnafFilingOutcome::classify($statusCode, $body, $agentError);

        if ($outcome->kind === \App\Service\Declaration\AnafFilingOutcome::TRANSIENT) {
            $this->filingQueue->retryLater($declaration, (string) $outcome->reason);

            return (string) $outcome->reason;
        }
        if ($outcome->kind === \App\Service\Declaration\AnafFilingOutcome::PERMANENT) {
            $declaration->setStatus(DeclarationStatus::ERROR);
            $declaration->setNextAttemptAt(null);
            $declaration->setErrorMessage(mb_substr((string) $outcome->reason, 0, 1000));
            $this->entityManager->flush();

            return (string) $outcome->reason;
        }

        $uploadId = $outcome->index;
        $parsed = $uploadId !== null ? ['index' => $uploadId, 'source' => 'was6dus'] : null;
        if ($parsed === null) {
            // JSON or XML answers of the older SPV upload path.
            $parsed = json_decode($body, true);
            if (!is_array($parsed)) {
                $xml = @simplexml_load_string($body);
                $parsed = $xml !== false ? json_decode((string) json_encode($xml), true) : ['raw' => mb_substr($body, 0, 2000)];
            }
            $uploadId = $parsed['id_solicitare'] ?? $parsed['index_incarcare'] ?? $parsed['id_incarcare'] ?? null;
        }

        if ($uploadId) {
            $declaration->setAnafUploadId((string) $uploadId);
        }
        $declaration->setStatus(DeclarationStatus::PROCESSING);
        $declaration->setErrorMessage(null);
        $this->filingQueue->clear($declaration);
        $declaration->setMetadata(array_merge($declaration->getMetadata() ?? [], [
            'uploadResult' => $parsed,
            'submittedViaAgent' => true,
        ]));
        $this->entityManager->flush();

        if ($uploadId) {
            $this->messageBus->dispatch(new CheckDeclarationStatusMessage(declarationId: (string) $declaration->getId()));
        }

        return null;
    }

    #[Route('/declarations/{uuid}/agent-result', methods: ['POST'])]
    public function agentResult(string $uuid, Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!$data) {
            return $this->json(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
        }

        $this->applyAgentResult($declaration, $data);

        return $this->json($declaration, context: ['groups' => ['declaration:detail']]);
    }

    /**
     * Prepare a sync operation — returns the ANAF URL + token for listaMesaje.
     * The frontend proxies this through the local agent for mTLS.
     */
    #[Route('/declarations/sync-prepare', methods: ['POST'])]
    public function syncPrepare(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $year = $data['year'] ?? (int) date('Y');

        $anafToken = $this->anafTokenResolver->resolveEntity($company);
        if ($anafToken === null) {
            return $this->json(['error' => 'No valid ANAF token available for this company.'], Response::HTTP_BAD_REQUEST);
        }

        $cif = (string) $company->getCif();
        $baseUrl = 'https://webserviced.anaf.ro/SPVWS2/rest';

        return $this->json([
            'anafUrl' => $baseUrl . '/listaMesaje?zile=60&cif=' . $cif,
            'anafToken' => $anafToken->getToken(),
            'year' => $year,
            'cif' => $cif,
        ]);
    }

    /**
     * Process ANAF listaMesaje response from the agent-proxied sync.
     * Creates/updates declarations and returns recipisas that need downloading.
     */
    #[Route('/declarations/sync-agent-result', methods: ['POST'])]
    public function syncAgentResult(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $statusCode = $data['statusCode'] ?? 200;
        $body = $data['body'] ?? '';
        $year = $data['year'] ?? (int) date('Y');

        if ($statusCode >= 400) {
            return $this->json(['error' => sprintf('ANAF returned HTTP %d: %s', $statusCode, substr($body, 0, 500))], Response::HTTP_BAD_GATEWAY);
        }

        // The body may arrive as a JSON string (double-encoded) or raw JSON
        if (is_string($body) && $body !== '' && $body[0] === '"') {
            $unwrapped = json_decode($body, true);
            if (is_string($unwrapped)) {
                $body = $unwrapped;
            }
        }

        // Parse ANAF response
        $parsed = is_array($body) ? $body : json_decode($body, true);
        if (!is_array($parsed)) {
            $xml = @simplexml_load_string($body);
            if ($xml !== false) {
                $parsed = json_decode(json_encode($xml), true);
            } else {
                return $this->json([
                    'error' => 'Failed to parse ANAF response.',
                    'hint' => substr((string) $body, 0, 300),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $messages = $parsed['mesaje'] ?? [];
        $stats = ['created' => 0, 'updated' => 0];
        $recipisas = [];

        // Archive every SPV message (somatii, decizii, notificari...), not only recipise.
        // Returns the PDFs the agent still has to fetch; the frontend downloads them.
        $spv = $this->spvIngestion->ingest($company, is_array($messages) ? $messages : []);
        $seen = []; // Track type+period combos processed in this sync to prevent duplicates
        $cif = (string) $company->getCif();
        $baseUrl = 'https://webserviced.anaf.ro/SPVWS2/rest';

        $anafToken = $this->anafTokenResolver->resolveEntity($company);
        $token = $anafToken?->getToken();

        foreach ($messages as $msg) {
            $tip = $msg['tip'] ?? '';

            if (stripos($tip, 'RECIPISA') === false && stripos($tip, 'recipisa') === false) {
                continue;
            }

            // Only process messages belonging to this company's CIF
            $msgCif = (string) ($msg['cif'] ?? '');
            if ($msgCif !== '' && $msgCif !== $cif) {
                continue;
            }

            $detalii = $msg['detalii'] ?? '';
            $parsedDetails = $this->parseRecipisaDetails($detalii);
            if ($parsedDetails === null) {
                continue;
            }

            $declType = $this->resolveDeclarationType($parsedDetails['type']);
            if ($declType === null) {
                continue;
            }

            if ($parsedDetails['year'] !== $year) {
                continue;
            }

            $month = $parsedDetails['month'] ?? 1;

            // Deduplicate: skip if we already processed this type+period in this sync
            $dedupKey = sprintf('%s_%d_%d', $declType->value, $parsedDetails['year'], $month);
            if (isset($seen[$dedupKey])) {
                // Still queue recipisa download for the existing declaration
                $downloadId = $msg['id_descarcare'] ?? $msg['id'] ?? null;
                if ($downloadId && $token && $seen[$dedupKey] !== null) {
                    $recipisas[] = [
                        'declarationId' => $seen[$dedupKey],
                        'downloadId' => (string) $downloadId,
                        'anafUrl' => $baseUrl . '/descarcare?id=' . $downloadId,
                        'anafToken' => $token,
                    ];
                }
                continue;
            }

            $existing = $this->declarationRepository->findByPeriod($company, $declType, $parsedDetails['year'], $month);

            if (empty($existing)) {
                $declaration = new \App\Entity\TaxDeclaration();
                $declaration->setCompany($company);
                $declaration->setType($declType);
                $declaration->setYear($parsedDetails['year']);
                $declaration->setMonth($month);
                $declaration->setPeriodType($declType->periodType());
                $declaration->setStatus(DeclarationStatus::ACCEPTED);
                $declaration->setMetadata([
                    'source' => 'anaf_sync',
                    'anafMessageId' => $msg['id'] ?? null,
                    'registrationNumber' => $parsedDetails['registrationNumber'] ?? null,
                    'anafCreatedAt' => $msg['data_creare'] ?? null,
                    'anafIdSolicitare' => $msg['id_solicitare'] ?? null,
                ]);

                $this->entityManager->persist($declaration);
                $this->entityManager->flush();
                $stats['created']++;
                $seen[$dedupKey] = (string) $declaration->getId();

                // Queue recipisa download
                $downloadId = $msg['id_descarcare'] ?? $msg['id'] ?? null;
                if ($downloadId && $token) {
                    $recipisas[] = [
                        'declarationId' => (string) $declaration->getId(),
                        'downloadId' => (string) $downloadId,
                        'anafUrl' => $baseUrl . '/descarcare?id=' . $downloadId,
                        'anafToken' => $token,
                    ];
                }
            } else {
                $seen[$dedupKey] = (string) $existing[0]->getId();
                foreach ($existing as $declaration) {
                    $updated = false;

                    if (in_array($declaration->getStatus(), [DeclarationStatus::SUBMITTED, DeclarationStatus::PROCESSING], true)) {
                        $declaration->setStatus(DeclarationStatus::ACCEPTED);
                        $declaration->setMetadata(array_merge($declaration->getMetadata() ?? [], [
                            'syncedFromAnaf' => true,
                            'anafMessageId' => $msg['id'] ?? null,
                            'registrationNumber' => $parsedDetails['registrationNumber'] ?? null,
                            'anafCreatedAt' => $msg['data_creare'] ?? null,
                            'anafIdSolicitare' => $msg['id_solicitare'] ?? null,
                        ]));
                        $updated = true;
                        $stats['updated']++;
                    }

                    if ($declaration->getRecipisaPath() === null) {
                        $downloadId = $msg['id_descarcare'] ?? $msg['id'] ?? null;
                        if ($downloadId && $token) {
                            $recipisas[] = [
                                'declarationId' => (string) $declaration->getId(),
                                'downloadId' => (string) $downloadId,
                                'anafUrl' => $baseUrl . '/descarcare?id=' . $downloadId,
                                'anafToken' => $token,
                            ];
                        }
                        $updated = true;
                    }

                    if ($updated) {
                        break;
                    }
                }
            }
        }

        $this->entityManager->flush();

        // Download recipisas server-side (descarcare only needs Bearer token, not mTLS)
        $this->downloadRecipisasServerSide($recipisas);

        return $this->json([
            'stats' => $stats,
            'spv' => ['created' => $spv['created'], 'skipped' => $spv['skipped']],
            'documents' => $spv['documents'],
        ]);
    }

    /**
     * Store a recipisa PDF downloaded via the agent proxy.
     */
    #[Route('/declarations/{uuid}/agent-recipisa', methods: ['POST'])]
    public function agentRecipisa(string $uuid, Request $request): JsonResponse
    {
        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $declaration = $this->manager->find($uuid);
        if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany())) {
            return $this->json(['error' => 'Declaration not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        $statusCode = $data['statusCode'] ?? 200;
        $body = $data['body'] ?? '';

        if ($statusCode >= 400) {
            return $this->json(['error' => 'Failed to download recipisa from ANAF.'], Response::HTTP_BAD_GATEWAY);
        }

        $company = $declaration->getCompany();
        $recipisaPath = sprintf(
            'declarations/%s/%s/%s_recipisa.pdf',
            $company->getId(),
            $declaration->getType()->value,
            $declaration->getId()
        );

        // Body may arrive as: byte array [37,80,68,70,...], base64 string, or raw binary string
        $bodyEncoding = $data['bodyEncoding'] ?? null;
        if (is_array($body)) {
            $body = implode('', array_map('chr', $body));
        } elseif ($bodyEncoding === 'base64') {
            $body = base64_decode($body) ?: $body;
        }

        $this->defaultStorage->write($recipisaPath, $body);
        $declaration->setRecipisaPath($recipisaPath);
        $this->entityManager->flush();

        return $this->json(['message' => 'Recipisa stored.']);
    }

    /**
     * Prepare a refresh-statuses operation — returns ANAF URL + token for listaMesaje.
     */
    #[Route('/declarations/refresh-prepare', methods: ['POST'])]
    public function refreshPrepare(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $anafToken = $this->anafTokenResolver->resolveEntity($company);
        if ($anafToken === null) {
            return $this->json(['error' => 'No valid ANAF token available for this company.'], Response::HTTP_BAD_REQUEST);
        }

        $cif = (string) $company->getCif();
        $baseUrl = 'https://webserviced.anaf.ro/SPVWS2/rest';

        return $this->json([
            'anafUrl' => $baseUrl . '/listaMesaje?zile=60&cif=' . $cif,
            'anafToken' => $anafToken->getToken(),
            'cif' => $cif,
        ]);
    }

    /**
     * Process ANAF listaMesaje response for status refresh.
     * Updates in-flight declarations and returns recipisas to download.
     */
    #[Route('/declarations/refresh-agent-result', methods: ['POST'])]
    public function refreshAgentResult(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::DECLARATION_SUBMIT)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $statusCode = $data['statusCode'] ?? 200;
        $body = $data['body'] ?? '';

        if ($statusCode >= 400) {
            return $this->json(['error' => sprintf('ANAF returned HTTP %d: %s', $statusCode, substr($body, 0, 500))], Response::HTTP_BAD_GATEWAY);
        }

        // Handle double-encoded JSON strings
        if (is_string($body) && $body !== '' && $body[0] === '"') {
            $unwrapped = json_decode($body, true);
            if (is_string($unwrapped)) {
                $body = $unwrapped;
            }
        }

        $parsed = is_array($body) ? $body : json_decode($body, true);
        if (!is_array($parsed)) {
            $xml = @simplexml_load_string($body);
            if ($xml !== false) {
                $parsed = json_decode(json_encode($xml), true);
            } else {
                return $this->json([
                    'error' => 'Failed to parse ANAF response.',
                    'hint' => substr((string) $body, 0, 300),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $messages = $parsed['mesaje'] ?? [];
        $stats = ['accepted' => 0, 'rejected' => 0];
        $recipisas = [];

        $anafToken = $this->anafTokenResolver->resolveEntity($company);
        $token = $anafToken?->getToken();
        $baseUrl = 'https://webserviced.anaf.ro/SPVWS2/rest';

        // Index messages by id_solicitare
        $messagesByUploadId = [];
        foreach ($messages as $msg) {
            $idSolicitare = $msg['id_solicitare'] ?? null;
            if ($idSolicitare !== null) {
                $messagesByUploadId[(string) $idSolicitare] = $msg;
            }
        }

        // Find in-flight declarations
        $inFlight = $this->declarationRepository->findByCompanyAndStatuses($company, [
            DeclarationStatus::SUBMITTED,
            DeclarationStatus::PROCESSING,
        ]);

        foreach ($inFlight as $declaration) {
            $uploadId = $declaration->getAnafUploadId();
            if ($uploadId === null) {
                continue;
            }

            $msg = $messagesByUploadId[$uploadId] ?? null;
            if ($msg === null) {
                continue;
            }

            $stare = $msg['stare'] ?? $msg['Stare'] ?? null;

            if ($stare === 'ok' || $stare === '1') {
                $declaration->setStatus(DeclarationStatus::ACCEPTED);
                $declaration->setMetadata(array_merge($declaration->getMetadata() ?? [], [
                    'statusRefresh' => $msg,
                ]));
                $stats['accepted']++;

                $downloadId = $msg['id_descarcare'] ?? $msg['id'] ?? null;
                if ($downloadId && $declaration->getRecipisaPath() === null && $token) {
                    $recipisas[] = [
                        'declarationId' => (string) $declaration->getId(),
                        'downloadId' => (string) $downloadId,
                        'anafUrl' => $baseUrl . '/descarcare?id=' . $downloadId,
                        'anafToken' => $token,
                    ];
                }
            } elseif ($stare === 'nok' || $stare === '2') {
                $errorMessage = $msg['Errors'] ?? $msg['eroare'] ?? 'Declaration rejected by ANAF.';
                if (is_array($errorMessage)) {
                    $errorMessage = implode('; ', $errorMessage);
                }

                $declaration->setStatus(DeclarationStatus::REJECTED);
                $declaration->setErrorMessage($errorMessage);
                $declaration->setMetadata(array_merge($declaration->getMetadata() ?? [], [
                    'statusRefresh' => $msg,
                ]));
                $stats['rejected']++;
            }
        }

        $this->entityManager->flush();

        // Download recipisas server-side (descarcare only needs Bearer token, not mTLS)
        $this->downloadRecipisasServerSide($recipisas);

        return $this->json([
            'stats' => $stats,
        ]);
    }

    /**
     * Download recipisas server-side using Bearer token (no mTLS needed).
     */
    private function downloadRecipisasServerSide(array $recipisas): void
    {
        foreach ($recipisas as $rec) {
            try {
                $declaration = $this->declarationRepository->find($rec['declarationId']);
                if (!$declaration || !$this->organizationContext->ownsCompany($declaration->getCompany()) || $declaration->getRecipisaPath() !== null) {
                    continue;
                }

                $content = $this->anafClient->downloadRecipisa($rec['downloadId'], $rec['anafToken']);

                $recipisaPath = sprintf(
                    'declarations/%s/%s/%s_recipisa.pdf',
                    $declaration->getCompany()->getId(),
                    $declaration->getType()->value,
                    $declaration->getId()
                );
                $this->defaultStorage->write($recipisaPath, $content);
                $declaration->setRecipisaPath($recipisaPath);
                $this->entityManager->flush();
            } catch (\Throwable) {
                // Non-critical — recipisa can be retried later
            }
        }
    }

    private function resolveCompany(Request $request): ?\App\Entity\Company
    {
        return $this->organizationContext->resolveCompany($request);
    }

    private function parseRecipisaDetails(string $detalii): ?array
    {
        $result = [];

        // Match declaration types: D300, D390, S1005, etc.
        if (preg_match('/tip\s+([DS]\d+)/i', $detalii, $m)) {
            $result['type'] = strtoupper($m[1]);
        } else {
            return null;
        }

        if (preg_match('/perioada\s+raportare\s+(\d{1,2})\.(\d{4})/i', $detalii, $m)) {
            $result['month'] = (int) $m[1];
            $result['year'] = (int) $m[2];
        } elseif (preg_match('/perioada\s+raportare\s+(\d{4})/i', $detalii, $m)) {
            $result['year'] = (int) $m[1];
            $result['month'] = 1;
        } else {
            return null;
        }

        // Extract numar_inregistrare (e.g. INTERNT-1045624064-2026/26-01-2026)
        if (preg_match('/numar_inregistrare\s+([^,]+)/i', $detalii, $m)) {
            $result['registrationNumber'] = trim($m[1]);
        }

        // Extract CIF from detalii
        if (preg_match('/CIF\s+(\d+)/i', $detalii, $m)) {
            $result['cif'] = $m[1];
        }

        return $result;
    }

    private function resolveDeclarationType(string $anafType): ?\App\Enum\DeclarationType
    {
        $normalized = strtolower($anafType);

        return \App\Enum\DeclarationType::tryFrom($normalized);
    }
}
