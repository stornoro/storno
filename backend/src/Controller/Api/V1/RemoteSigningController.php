<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Entity\RemoteSigningAgent;
use App\Entity\RemoteSignRequest;
use App\Entity\User;
use App\Security\OrganizationContext;
use App\Security\Permission;
use App\Service\LicenseManager;
use App\Service\MfaService;
use App\Service\RemoteSigning\RemoteSigningService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Signing from another device through the agent on the user's computer: the
 * side the person's devices talk to. Paid plans only.
 *
 * Anything that acts needs a signed-in session. API keys and OAuth tokens may
 * only read the state (with `settings.view`): a wrong PIN counts against the
 * physical token, so a leaked key must not be able to send requests.
 */
#[Route('/api/v1/remote-signing')]
class RemoteSigningController extends AbstractController
{
    public function __construct(
        private readonly RemoteSigningService $remoteSigning,
        private readonly OrganizationContext $organizationContext,
        private readonly LicenseManager $licenseManager,
        private readonly MfaService $mfaService,
    ) {
    }

    #[Route('/agents', methods: ['GET'])]
    public function agents(): JsonResponse
    {
        if ($guard = $this->guard(requirePlan: false, readOnly: true)) {
            return $guard;
        }
        $org = $this->organizationContext->getOrganization();

        return $this->json([
            'available' => $this->licenseManager->canUseRemoteSigning($org),
            'ttlSeconds' => RemoteSignRequest::TTL_SECONDS,
            'maxDocuments' => RemoteSignRequest::MAX_DOCUMENTS,
            'maxFileBytes' => RemoteSigningService::MAX_FILE_BYTES,
            'maxTotalBytes' => RemoteSigningService::MAX_TOTAL_BYTES,
            'data' => array_map(static fn (RemoteSigningAgent $a) => $a->toArray(), $this->remoteSigning->agentsOf($this->user(), $org)),
        ]);
    }

    /** Called by the web app open on the computer that runs the agent, with the key the local agent showed it. */
    #[Route('/agents', methods: ['POST'])]
    public function registerAgent(Request $request): JsonResponse
    {
        if ($guard = $this->guard()) {
            return $guard;
        }
        $user = $this->user();
        $data = json_decode($request->getContent(), true) ?: [];

        if ($user->requiresMfa()) {
            $verificationToken = $data['verification_token'] ?? null;
            if (!\is_string($verificationToken) || !$this->mfaService->validateVerificationToken($verificationToken, $user)) {
                return $this->json(['error' => 'mfa_required', 'error_description' => 'Step-up MFA verification required.'], Response::HTTP_FORBIDDEN);
            }
        }

        $publicKey = \is_string($data['publicKey'] ?? null) ? $data['publicKey'] : '';
        $raw = base64_decode($publicKey, true);
        if ($raw === false || \strlen($raw) !== 32) {
            return $this->json(['error' => 'Field "publicKey" must be a 32-byte key in base64.', 'code' => 'INVALID_PUBLIC_KEY'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $platform = \is_string($data['platform'] ?? null) ? $data['platform'] : '';
        if (!\in_array($platform, ['darwin', 'win32', 'linux'], true)) {
            return $this->json(['error' => 'Field "platform" is not valid.', 'code' => 'INVALID_PLATFORM'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $name = trim(\is_string($data['name'] ?? null) ? $data['name'] : '');

        [$agent, $apiKey] = $this->remoteSigning->registerAgent($user, $this->organizationContext->getOrganization(), base64_encode($raw), $name, $platform);

        return $this->json(['agent' => $agent->toArray(), 'apiKey' => $apiKey, 'apiTokenId' => $agent->getApiToken()?->getId()?->toRfc4122()], Response::HTTP_CREATED);
    }

    #[Route('/agents/{id}', methods: ['DELETE'])]
    public function revokeAgent(string $id): JsonResponse
    {
        if ($guard = $this->guard(requirePlan: false)) {
            return $guard;
        }
        $agent = $this->remoteSigning->findAgentOf($this->user(), $id);
        if (!$agent) {
            return $this->json(['error' => 'Agent not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->remoteSigning->revokeAgent($agent, $this->user());

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/requests', methods: ['GET'])]
    public function requests(): JsonResponse
    {
        if ($guard = $this->guard(requirePlan: false, readOnly: true)) {
            return $guard;
        }
        foreach ($this->remoteSigning->agentsOf($this->user(), $this->organizationContext->getOrganization()) as $agent) {
            $this->remoteSigning->expireStale($agent);
        }

        return $this->json(['data' => array_map(static fn (RemoteSignRequest $r) => $r->toArray(), $this->remoteSigning->recentRequestsOf($this->user()))]);
    }

    /**
     * Multipart: id (uuid chosen by the device and written inside the sealed
     * message), agentId, certificateId, sealed, visible, placement (JSON), files[].
     */
    #[Route('/requests', methods: ['POST'])]
    public function createRequest(Request $request): JsonResponse
    {
        if ($guard = $this->guard()) {
            return $guard;
        }
        $user = $this->user();

        // A body over the server's limit arrives with no fields at all: say so instead of "id is missing".
        if ($request->request->count() === 0 && $request->files->count() === 0 && (int) $request->headers->get('Content-Length', '0') > 0) {
            return $this->json(['error' => 'Documentele depășesc împreună 20 MB. Trimite-le în mai multe cereri.', 'code' => 'TOTAL_TOO_LARGE'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $id = (string) $request->request->get('id', '');
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Field "id" must be a UUID.', 'code' => 'INVALID_ID'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $agent = $this->remoteSigning->findAgentOf($user, (string) $request->request->get('agentId', ''));
        if (!$agent || $agent->getOrganization() !== $this->organizationContext->getOrganization()) {
            return $this->json(['error' => 'Agent not found.'], Response::HTTP_NOT_FOUND);
        }
        if ($agent->isLocked()) {
            return $this->json(['error' => 'Semnarea de la distanță este blocată după PIN-uri greșite. Se deblochează doar de la calculator.', 'code' => 'AGENT_LOCKED'], Response::HTTP_CONFLICT);
        }
        if (!$agent->isOnline()) {
            return $this->json(['error' => 'Calculatorul cu agentul de semnare nu răspunde. Verifică să fie pornit și conectat la internet.', 'code' => 'AGENT_OFFLINE'], Response::HTTP_CONFLICT);
        }
        $certificateId = trim((string) $request->request->get('certificateId', ''));
        if ($certificateId === '' || !$agent->offersCertificate($certificateId)) {
            return $this->json(['error' => 'Certificatul nu este disponibil pe agent. Verifică să fie tokenul conectat.', 'code' => 'CERTIFICATE_UNAVAILABLE'], Response::HTTP_CONFLICT);
        }

        $sealed = (string) $request->request->get('sealed', '');
        $sealedRaw = base64_decode($sealed, true);
        // Sender key (32) + nonce (24) + authenticator (16) + at least a few bytes of message.
        if ($sealedRaw === false || \strlen($sealedRaw) < 80 || \strlen($sealedRaw) > 8192) {
            return $this->json(['error' => 'Field "sealed" is not valid.', 'code' => 'INVALID_SEALED'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $placement = null;
        $placementRaw = $request->request->get('placement');
        if (\is_string($placementRaw) && $placementRaw !== '') {
            $placement = json_decode($placementRaw, true);
            if (!\is_array($placement) || \strlen($placementRaw) > 2000) {
                return $this->json(['error' => 'Field "placement" is not valid.', 'code' => 'INVALID_PLACEMENT'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $visible = !\in_array((string) $request->request->get('visible', '1'), ['0', 'false'], true);

        $uploads = $request->files->get('files') ?? $request->files->get('file') ?? [];
        $uploads = \is_array($uploads) ? array_values($uploads) : [$uploads];
        if ($uploads === [] || \count($uploads) > RemoteSignRequest::MAX_DOCUMENTS) {
            return $this->json(['error' => sprintf('Trimite între 1 și %d documente PDF.', RemoteSignRequest::MAX_DOCUMENTS), 'code' => 'DOCUMENT_COUNT'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // Optional, same order as the files. Some clients cannot control how the multipart header
        // spells a file name (the phone sends it percent-encoded), so they send the names apart.
        $names = $request->request->all()['names'] ?? [];
        $names = \is_array($names) ? array_values($names) : [];
        $files = [];
        $total = 0;
        foreach ($uploads as $index => $upload) {
            if (!$upload instanceof UploadedFile || !$upload->isValid()) {
                return $this->json(['error' => 'Un fișier nu a putut fi încărcat.', 'code' => 'UPLOAD_FAILED'], Response::HTTP_BAD_REQUEST);
            }
            if ($upload->getSize() > RemoteSigningService::MAX_FILE_BYTES) {
                return $this->json(['error' => 'Un fișier depășește 15 MB.', 'code' => 'FILE_TOO_LARGE'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
            $total += (int) $upload->getSize();
            if ($total > RemoteSigningService::MAX_TOTAL_BYTES) {
                return $this->json(['error' => 'Documentele depășesc împreună 20 MB. Trimite-le în mai multe cereri.', 'code' => 'TOTAL_TOO_LARGE'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
            $content = (string) file_get_contents($upload->getPathname());
            if (!str_starts_with($content, '%PDF')) {
                return $this->json(['error' => 'Se pot semna doar documente PDF.', 'code' => 'FILE_TYPE'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $given = $names[$index] ?? null;
            $rawName = \is_string($given) && trim($given) !== '' ? $given : (string) $upload->getClientOriginalName();
            $name = trim(basename(str_replace('\\', '/', $rawName)));
            $name = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?? '', 0, 255);
            $files[] = ['name' => $name !== '' ? $name : 'document.pdf', 'content' => $content];
        }

        if ($this->remoteSigning->requestExists($id)) {
            return $this->json(['error' => 'A request with this id already exists.', 'code' => 'DUPLICATE_REQUEST'], Response::HTTP_CONFLICT);
        }
        $this->remoteSigning->expireStale($agent);
        if ($this->remoteSigning->countOpenRequestsOf($user) >= RemoteSigningService::MAX_OPEN_REQUESTS_PER_USER) {
            return $this->json(['error' => 'Ai deja cereri de semnare în așteptare. Așteaptă să se termine.', 'code' => 'TOO_MANY_REQUESTS'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $created = $this->remoteSigning->createRequest(
            Uuid::fromString($id),
            $agent,
            $user,
            $this->organizationContext->resolveCompany($request),
            $certificateId,
            base64_encode($sealedRaw),
            $placement,
            $visible,
            $files,
            $request->getClientIp(),
            $request->headers->get('User-Agent'),
        );

        return $this->json($created->toArray(), Response::HTTP_CREATED);
    }

    #[Route('/requests/{id}', methods: ['GET'])]
    public function requestStatus(string $id): JsonResponse
    {
        if ($guard = $this->guard(requirePlan: false, readOnly: true)) {
            return $guard;
        }
        $signRequest = $this->remoteSigning->findRequestOf($this->user(), $id);
        if (!$signRequest) {
            return $this->json(['error' => 'Request not found.'], Response::HTTP_NOT_FOUND);
        }
        if ($signRequest->isOpen() && $signRequest->isPastDeadline()) {
            $this->remoteSigning->expireStale($signRequest->getAgent());
        }

        return $this->json($signRequest->toArray());
    }

    #[Route('/requests/{id}/cancel', methods: ['POST'])]
    public function cancel(string $id): JsonResponse
    {
        if ($guard = $this->guard(requirePlan: false)) {
            return $guard;
        }
        $signRequest = $this->remoteSigning->findRequestOf($this->user(), $id);
        if (!$signRequest) {
            return $this->json(['error' => 'Request not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->remoteSigning->cancel($signRequest)) {
            return $this->json(['error' => 'Cererea a fost deja preluată de agent și nu mai poate fi anulată.', 'code' => 'NOT_CANCELLABLE'] + ['request' => $signRequest->toArray()], Response::HTTP_CONFLICT);
        }

        return $this->json($signRequest->toArray());
    }

    #[Route('/requests/{id}/documents/{documentId}/download', methods: ['GET'])]
    public function download(string $id, string $documentId): Response
    {
        if ($guard = $this->guard(requirePlan: false)) {
            return $guard;
        }
        $signRequest = $this->remoteSigning->findRequestOf($this->user(), $id);
        $document = $signRequest?->findDocument($documentId);
        $content = $document && $signRequest->getState() === RemoteSignRequest::STATE_SIGNED ? $this->remoteSigning->readSigned($document) : null;
        if ($content === null) {
            return $this->json(['error' => 'Signed document not found.'], Response::HTTP_NOT_FOUND);
        }

        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $document->getSignedName()) ?: 'document-semnat.pdf';

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, str_replace(['/', '\\', '%'], '_', $document->getSignedName()), $fallback),
            'Content-Length' => (string) \strlen($content),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }

    private function guard(bool $requirePlan = true, bool $readOnly = false): ?JsonResponse
    {
        if (!$this->getUser() instanceof User) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }
        if ($this->organizationContext->isTokenAuth()) {
            if (!$readOnly) {
                return $this->json(['error' => 'Remote signing needs a signed-in session. API keys and OAuth tokens can only read its state.', 'code' => 'SESSION_REQUIRED'], Response::HTTP_FORBIDDEN);
            }
            // The agent's own key holds no permission, so it stops here too.
            if (!$this->organizationContext->hasPermission(Permission::SETTINGS_VIEW)) {
                return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
            }
        }
        $org = $this->organizationContext->getOrganization();
        if (!$org) {
            return $this->json(['error' => 'Organization not found.'], Response::HTTP_NOT_FOUND);
        }
        if ($requirePlan && !$this->licenseManager->canUseRemoteSigning($org)) {
            return $this->json(['error' => 'Semnarea de la distanță este disponibilă doar pe abonamentele plătite.', 'code' => 'PLAN_LIMIT'], Response::HTTP_PAYMENT_REQUIRED);
        }

        return null;
    }
}
