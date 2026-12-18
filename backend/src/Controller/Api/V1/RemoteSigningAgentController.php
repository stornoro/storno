<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Entity\ApiToken;
use App\Entity\RemoteSignDocument;
use App\Entity\RemoteSigningAgent;
use App\Entity\RemoteSignRequest;
use App\Service\LicenseManager;
use App\Service\RemoteSigning\RemoteSigningService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The side the signing agent talks to. It authenticates with the API key made
 * when the agent was registered; that key carries one scope, which opens these
 * routes and no permission anywhere else.
 */
#[Route('/api/v1/remote-signing/agent')]
class RemoteSigningAgentController extends AbstractController
{
    /** The largest signed PDF accepted back: the input limit plus room for signatures. */
    private const MAX_SIGNED_BYTES = RemoteSigningService::MAX_FILE_BYTES + 2 * 1024 * 1024;

    public function __construct(
        private readonly RemoteSigningService $remoteSigning,
        private readonly LicenseManager $licenseManager,
    ) {
    }

    #[Route('/heartbeat', methods: ['POST'])]
    public function heartbeat(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $data = json_decode($request->getContent(), true) ?: [];
        if (\is_string($data['agentId'] ?? null) && $data['agentId'] !== $agent->getId()->toRfc4122()) {
            return $this->json(['error' => 'This key belongs to another agent.', 'code' => 'AGENT_UNKNOWN'], Response::HTTP_FORBIDDEN);
        }

        $this->remoteSigning->heartbeat($agent, $data);
        $claimed = $this->remoteSigning->claimNext($agent);

        return $this->json(['request' => $claimed ? [
            'id' => $claimed->getId()->toRfc4122(),
            'certificateId' => $claimed->getCertificateId(),
            'sealed' => $claimed->getSealed(),
            'placement' => $claimed->getPlacement(),
            'visible' => $claimed->isVisible(),
            'expiresAt' => $claimed->getExpiresAt()->format(\DATE_ATOM),
            'requestedBy' => $claimed->getUser()->getFullName(),
            'documents' => array_map(static fn (RemoteSignDocument $d) => [
                'id' => $d->getId()->toRfc4122(),
                'name' => $d->getName(),
                'sha256' => $d->getSha256(),
                'size' => $d->getSize(),
            ], $claimed->getDocuments()->toArray()),
        ] : null]);
    }

    #[Route('/requests/{id}/documents/{documentId}', methods: ['GET'])]
    public function document(string $id, string $documentId, Request $request): Response
    {
        $found = $this->claimedDocument($request, $id, $documentId);
        if ($found instanceof JsonResponse) {
            return $found;
        }
        $content = $this->remoteSigning->readInput($found);
        if ($content === null) {
            return $this->json(['error' => 'Document not found.'], Response::HTTP_NOT_FOUND);
        }

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) \strlen($content),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[Route('/requests/{id}/documents/{documentId}/signed', methods: ['POST'])]
    public function signed(string $id, string $documentId, Request $request): JsonResponse
    {
        $found = $this->claimedDocument($request, $id, $documentId);
        if ($found instanceof JsonResponse) {
            return $found;
        }
        $content = (string) $request->getContent();
        if (\strlen($content) > self::MAX_SIGNED_BYTES) {
            return $this->json(['error' => 'Signed document too large.', 'code' => 'FILE_TOO_LARGE'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (!str_starts_with($content, '%PDF')) {
            return $this->json(['error' => 'Signed document is not a PDF.', 'code' => 'FILE_TYPE'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($found->getSignedPath() !== null) {
            return $this->json(['error' => 'Signed document already received.', 'code' => 'ALREADY_RECEIVED'], Response::HTTP_CONFLICT);
        }
        $this->remoteSigning->storeSigned($found, $content);

        return $this->json(['sha256' => $found->getSignedSha256(), 'size' => $found->getSignedSize()], Response::HTTP_CREATED);
    }

    #[Route('/requests/{id}/result', methods: ['POST'])]
    public function result(string $id, Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $signRequest = $this->remoteSigning->findRequestOfAgent($agent, $id);
        if (!$signRequest) {
            return $this->json(['error' => 'Request not found.'], Response::HTTP_NOT_FOUND);
        }
        if ($signRequest->getState() !== RemoteSignRequest::STATE_CLAIMED) {
            // Already closed (reported twice, or timed out meanwhile): the first outcome stands.
            return $this->json(['state' => $signRequest->getState()], Response::HTTP_CONFLICT);
        }
        if ($signRequest->isPastGrace()) {
            $this->remoteSigning->expireStale($agent);

            return $this->json(['state' => $signRequest->getState(), 'code' => 'REQUEST_CLOSED'], Response::HTTP_CONFLICT);
        }
        $this->remoteSigning->applyResult($signRequest, json_decode($request->getContent(), true) ?: []);

        return $this->json(['state' => $signRequest->getState()]);
    }

    private function claimedDocument(Request $request, string $id, string $documentId): RemoteSignDocument|JsonResponse
    {
        $agent = $this->agent($request);
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $signRequest = $this->remoteSigning->findRequestOfAgent($agent, $id);
        $document = $signRequest?->findDocument($documentId);
        if (!$document) {
            return $this->json(['error' => 'Document not found.'], Response::HTTP_NOT_FOUND);
        }
        if ($signRequest->isOpen() && $signRequest->isPastGrace()) {
            $this->remoteSigning->expireStale($agent);
        }
        if ($signRequest->getState() !== RemoteSignRequest::STATE_CLAIMED) {
            return $this->json(['error' => 'The request is closed.', 'code' => 'REQUEST_CLOSED'], Response::HTTP_CONFLICT);
        }

        return $document;
    }

    private function agent(Request $request): RemoteSigningAgent|JsonResponse
    {
        $token = $request->attributes->get('_api_token');
        if (!$token instanceof ApiToken || !$token->hasScope(RemoteSigningAgent::TOKEN_SCOPE)) {
            return $this->json(['error' => 'This route is for the signing agent.', 'code' => 'AGENT_KEY'], Response::HTTP_FORBIDDEN);
        }
        $agent = $this->remoteSigning->findAgentByToken($token);
        if (!$agent) {
            return $this->json(['error' => 'Agent not registered.', 'code' => 'AGENT_UNKNOWN'], Response::HTTP_FORBIDDEN);
        }
        // A subscription that lapsed stops the agent too: it switches itself off on a 403.
        if (!$this->licenseManager->canUseRemoteSigning($agent->getOrganization())) {
            return $this->json(['error' => 'Remote signing is not available on this plan.', 'code' => 'PLAN_LIMIT'], Response::HTTP_FORBIDDEN);
        }

        return $agent;
    }
}
