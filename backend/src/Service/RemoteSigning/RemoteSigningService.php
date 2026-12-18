<?php

declare(strict_types=1);

namespace App\Service\RemoteSigning;

use App\Entity\ApiToken;
use App\Entity\AuditLog;
use App\Entity\Company;
use App\Entity\Organization;
use App\Entity\RemoteSignDocument;
use App\Entity\RemoteSigningAgent;
use App\Entity\RemoteSignRequest;
use App\Entity\User;
use App\Repository\RemoteSigningAgentRepository;
use App\Repository\RemoteSignRequestRepository;
use App\Service\ApiTokenService;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Relays sign requests between a person's devices and the signing agent on
 * their computer.
 *
 * The backend is a relay and a record. It never sees the PIN (sealed to the
 * agent's key by the device) and cannot make the agent sign another document
 * (the agent checks each file against the hashes inside the sealed message).
 * Files go to the platform storage, see services.yaml.
 * What it does enforce: who may ask, the deadline, one use per request, and
 * that files are deleted when the request ends.
 */
class RemoteSigningService
{
    public const MAX_FILE_BYTES = 15 * 1024 * 1024;
    /** All files of one request together. The web server accepts a 25 MB body. */
    public const MAX_TOTAL_BYTES = 20 * 1024 * 1024;
    /** Signed copies are kept this long for download, then purged. */
    public const SIGNED_RETENTION_DAYS = 30;
    public const MAX_OPEN_REQUESTS_PER_USER = 3;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RemoteSigningAgentRepository $agents,
        private readonly RemoteSignRequestRepository $requests,
        private readonly ApiTokenService $apiTokenService,
        private readonly FilesystemOperator $platformStorage,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ── Agents ──────────────────────────────────────────────────────

    /** @return RemoteSigningAgent[] */
    public function agentsOf(User $user, Organization $organization): array
    {
        return $this->agents->createQueryBuilder('a')
            ->andWhere('a.user = :user')->setParameter('user', $user)
            ->andWhere('a.organization = :org')->setParameter('org', $organization)
            ->andWhere('a.revokedAt IS NULL')
            ->orderBy('a.createdAt', 'DESC')
            ->getQuery()->getResult();
    }

    public function findAgentOf(User $user, string $id): ?RemoteSigningAgent
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $agent = $this->agents->find($id);

        return $agent && $agent->getRevokedAt() === null && $agent->getUser() === $user ? $agent : null;
    }

    public function findAgentByToken(ApiToken $token): ?RemoteSigningAgent
    {
        return $this->agents->createQueryBuilder('a')
            ->andWhere('a.apiToken = :token')->setParameter('token', $token)
            ->andWhere('a.revokedAt IS NULL')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /**
     * Register the agent of this computer for the user, or register it again with
     * a fresh key. Returns the agent and the raw API key, shown this once.
     *
     * @return array{0: RemoteSigningAgent, 1: string}
     */
    public function registerAgent(User $user, Organization $organization, string $publicKey, string $name, string $platform): array
    {
        $agent = $this->agents->createQueryBuilder('a')
            ->andWhere('a.user = :user')->setParameter('user', $user)
            ->andWhere('a.organization = :org')->setParameter('org', $organization)
            ->andWhere('a.publicKey = :key')->setParameter('key', $publicKey)
            ->andWhere('a.revokedAt IS NULL')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        if ($agent === null) {
            $agent = new RemoteSigningAgent($user, $organization);
            $agent->setPublicKey($publicKey);
            $this->entityManager->persist($agent);
        } else {
            // The same computer switched on again: its previous key stops working.
            $agent->getApiToken()?->setRevokedAt(new \DateTimeImmutable());
            $agent->setLocked(false);
        }
        $agent->setName($name !== '' ? $name : 'Storno Agent')->setPlatform($platform);

        $generated = $this->apiTokenService->generateToken();
        $token = (new ApiToken())
            ->setUser($user)
            ->setOrganization($organization)
            ->setName(mb_substr('Storno Agent - semnare de la distanță - ' . $agent->getName(), 0, 255))
            ->setTokenHash($generated['hash'])
            ->setTokenPrefix($generated['prefix'])
            ->setScopes([RemoteSigningAgent::TOKEN_SCOPE]);
        $this->entityManager->persist($token);
        $agent->setApiToken($token);
        $this->entityManager->flush();

        $this->audit('remote_sign.agent_registered', 'RemoteSigningAgent', (string) $agent->getId(), $user, [
            'name' => $agent->getName(), 'platform' => $agent->getPlatform(),
        ]);

        return [$agent, $generated['raw']];
    }

    public function revokeAgent(RemoteSigningAgent $agent, User $by): void
    {
        $now = new \DateTimeImmutable();
        $agent->setRevokedAt($now);
        $agent->getApiToken()?->setRevokedAt($now);
        foreach ($this->openRequestsOf($agent) as $request) {
            $this->finish($request, RemoteSignRequest::STATE_CANCELLED, 'agent-revoked', 'Agentul a fost deconectat din cont.');
        }
        $this->entityManager->flush();
        $this->audit('remote_sign.agent_revoked', 'RemoteSigningAgent', (string) $agent->getId(), $by, ['name' => $agent->getName()]);
    }

    /** What the agent reports every few seconds. */
    public function heartbeat(RemoteSigningAgent $agent, array $data): void
    {
        $certificates = [];
        foreach (\array_slice(\is_array($data['certificates'] ?? null) ? $data['certificates'] : [], 0, 20) as $certificate) {
            if (!\is_array($certificate) || !\is_string($certificate['id'] ?? null) || $certificate['id'] === '') {
                continue;
            }
            $certificates[] = [
                'id' => mb_substr($certificate['id'], 0, 128),
                'subject' => mb_substr((string) ($certificate['subject'] ?? ''), 0, 500),
                'issuer' => mb_substr((string) ($certificate['issuer'] ?? ''), 0, 500),
                'notAfter' => \is_string($certificate['notAfter'] ?? null) ? mb_substr($certificate['notAfter'], 0, 40) : null,
                'kind' => mb_substr((string) ($certificate['kind'] ?? 'token'), 0, 20),
            ];
        }
        $agent
            ->setCertificates($certificates)
            ->setTokenPresent(($data['tokenPresent'] ?? false) === true && $certificates !== [])
            ->setLocked(($data['locked'] ?? false) === true)
            ->setVersion(\is_string($data['version'] ?? null) ? $data['version'] : $agent->getVersion());
        // The agent calls every few seconds; the time is written at most every 8, which keeps "online" exact enough.
        $now = new \DateTimeImmutable();
        if ($agent->getLastSeenAt() === null || $now->getTimestamp() - $agent->getLastSeenAt()->getTimestamp() >= 8) {
            $agent->setLastSeenAt($now);
        }
        if (\is_string($data['name'] ?? null) && $data['name'] !== '') {
            $agent->setName($data['name']);
        }
        if (\is_string($data['platform'] ?? null) && $data['platform'] !== '') {
            $agent->setPlatform($data['platform']);
        }
        $this->entityManager->flush();
    }

    // ── Requests ────────────────────────────────────────────────────

    public function findRequestOf(User $user, string $id): ?RemoteSignRequest
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $request = $this->requests->find($id);

        return $request && $request->getUser() === $user ? $request : null;
    }

    public function findRequestOfAgent(RemoteSigningAgent $agent, string $id): ?RemoteSignRequest
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $request = $this->requests->find($id);

        return $request && $request->getAgent() === $agent ? $request : null;
    }

    /** @return RemoteSignRequest[] */
    public function recentRequestsOf(User $user, int $limit = 20): array
    {
        return $this->requests->createQueryBuilder('r')
            ->andWhere('r.user = :user')->setParameter('user', $user)
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    public function countOpenRequestsOf(User $user): int
    {
        return (int) $this->requests->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.user = :user')->setParameter('user', $user)
            ->andWhere('r.state IN (:states)')->setParameter('states', RemoteSignRequest::OPEN_STATES)
            ->andWhere('r.expiresAt > :now')->setParameter('now', new \DateTimeImmutable())
            ->getQuery()->getSingleScalarResult();
    }

    public function requestExists(string $id): bool
    {
        return $this->requests->find($id) !== null;
    }

    /**
     * @param array<int, array{name: string, content: string}> $files
     */
    public function createRequest(
        Uuid $id,
        RemoteSigningAgent $agent,
        User $user,
        ?Company $company,
        string $certificateId,
        string $sealed,
        ?array $placement,
        bool $visible,
        array $files,
        ?string $clientIp,
        ?string $userAgent,
    ): RemoteSignRequest {
        $request = (new RemoteSignRequest($id, $agent, $user))
            ->setCompany($company)
            ->setCertificateId($certificateId)
            ->setSealed($sealed)
            ->setPlacement($placement)
            ->setVisible($visible)
            ->setClientIp($clientIp)
            ->setClientUserAgent($userAgent);

        $written = [];
        try {
            foreach (array_values($files) as $position => $file) {
                $document = new RemoteSignDocument($request, $position, $file['name'], hash('sha256', $file['content']), \strlen($file['content']));
                $path = sprintf('remote-signing/%s/%s-input.pdf', $id->toRfc4122(), $document->getId()->toRfc4122());
                $this->platformStorage->write($path, $file['content']);
                $written[] = $path;
                $document->setInputPath($path);
                $request->addDocument($document);
            }
            $this->entityManager->persist($request);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                $this->deleteQuietly($path);
            }
            throw $e;
        }

        return $request;
    }

    /**
     * Close what ran out of time: a request nobody took by its deadline, and a
     * request that was taken but never reported on.
     */
    public function expireStale(?RemoteSigningAgent $agent = null): int
    {
        $now = new \DateTimeImmutable();
        $qb = $this->requests->createQueryBuilder('r')
            ->andWhere('r.state IN (:states)')->setParameter('states', RemoteSignRequest::OPEN_STATES)
            ->andWhere('r.expiresAt < :now')->setParameter('now', $now)
            ->setMaxResults(100);
        if ($agent !== null) {
            $qb->andWhere('r.agent = :agent')->setParameter('agent', $agent);
        }

        $closed = 0;
        foreach ($qb->getQuery()->getResult() as $request) {
            /** @var RemoteSignRequest $request */
            if ($request->getState() === RemoteSignRequest::STATE_PENDING) {
                $this->finish($request, RemoteSignRequest::STATE_EXPIRED, 'expired', 'Agentul nu a preluat cererea la timp.');
                ++$closed;
            } elseif ($now->getTimestamp() - $request->getExpiresAt()->getTimestamp() > RemoteSignRequest::CLAIM_GRACE_SECONDS) {
                $this->finish($request, RemoteSignRequest::STATE_FAILED, 'agent-silent', 'Agentul a preluat cererea, dar nu a mai răspuns.');
                ++$closed;
            }
        }
        if ($closed > 0) {
            $this->entityManager->flush();
        }

        return $closed;
    }

    /**
     * Hand the oldest waiting request to the agent, at most once: the state moves
     * from pending to claimed in a single conditional update, so two calls that
     * race get one winner.
     */
    public function claimNext(RemoteSigningAgent $agent): ?RemoteSignRequest
    {
        $this->expireStale($agent);
        if ($agent->isLocked()) {
            return null;
        }

        $candidates = $this->requests->createQueryBuilder('r')
            ->select('r.id')
            ->andWhere('r.agent = :agent')->setParameter('agent', $agent)
            ->andWhere('r.state = :state')->setParameter('state', RemoteSignRequest::STATE_PENDING)
            ->andWhere('r.expiresAt > :now')->setParameter('now', new \DateTimeImmutable())
            ->orderBy('r.createdAt', 'ASC')
            ->setMaxResults(3)
            ->getQuery()->getSingleColumnResult();

        foreach ($candidates as $candidate) {
            $id = $candidate instanceof Uuid ? $candidate->toRfc4122() : (string) $candidate;
            $won = $this->entityManager->createQuery(
                'UPDATE ' . RemoteSignRequest::class . ' r SET r.state = :claimed, r.claimedAt = :now WHERE r.id = :id AND r.state = :pending'
            )->execute([
                'claimed' => RemoteSignRequest::STATE_CLAIMED,
                'pending' => RemoteSignRequest::STATE_PENDING,
                'now' => new \DateTimeImmutable(),
                'id' => $id,
            ]);
            if ($won === 1) {
                $request = $this->requests->find($id);
                if ($request !== null) {
                    $this->entityManager->refresh($request);
                }

                return $request;
            }
        }

        return null;
    }

    public function readInput(RemoteSignDocument $document): ?string
    {
        $path = $document->getInputPath();
        if ($path === null || !$this->platformStorage->fileExists($path)) {
            return null;
        }

        return $this->platformStorage->read($path);
    }

    public function readSigned(RemoteSignDocument $document): ?string
    {
        $path = $document->getSignedPath();
        if ($path === null || !$this->platformStorage->fileExists($path)) {
            return null;
        }

        return $this->platformStorage->read($path);
    }

    public function storeSigned(RemoteSignDocument $document, string $content): void
    {
        $request = $document->getRequest();
        $path = sprintf('remote-signing/%s/%s-signed.pdf', $request->getId()->toRfc4122(), $document->getId()->toRfc4122());
        $this->platformStorage->write($path, $content);
        $document->setSigned($path, hash('sha256', $content), \strlen($content));
        $this->entityManager->flush();
    }

    /**
     * Record what the agent did with a request it had taken.
     *
     * @param array{state?: mixed, failure?: mixed, message?: mixed, locked?: mixed, documents?: mixed} $result
     */
    public function applyResult(RemoteSignRequest $request, array $result): void
    {
        $reported = [];
        foreach (\is_array($result['documents'] ?? null) ? $result['documents'] : [] as $entry) {
            if (\is_array($entry) && \is_string($entry['id'] ?? null)) {
                $reported[$entry['id']] = $entry;
            }
        }

        $allSigned = true;
        foreach ($request->getDocuments() as $document) {
            $entry = $reported[$document->getId()->toRfc4122()] ?? null;
            $outcome = \is_string($entry['outcome'] ?? null) ? $entry['outcome'] : RemoteSignDocument::OUTCOME_SKIPPED;
            $message = \is_string($entry['message'] ?? null) ? $entry['message'] : null;
            // "Signed" counts only with the signed file in storage.
            if ($outcome === RemoteSignDocument::OUTCOME_SIGNED && $document->getSignedPath() === null) {
                $outcome = RemoteSignDocument::OUTCOME_FAILED;
                $message = 'Documentul semnat nu a ajuns la server.';
            }
            if (!\in_array($outcome, [RemoteSignDocument::OUTCOME_SIGNED, RemoteSignDocument::OUTCOME_FAILED, RemoteSignDocument::OUTCOME_SKIPPED], true)) {
                $outcome = RemoteSignDocument::OUTCOME_FAILED;
            }
            $document->setOutcome($outcome, $message);
            $allSigned = $allSigned && $outcome === RemoteSignDocument::OUTCOME_SIGNED;
        }

        $signed = ($result['state'] ?? null) === RemoteSignRequest::STATE_SIGNED && $allSigned && \count($request->getDocuments()) > 0;
        if (($result['locked'] ?? false) === true) {
            $request->getAgent()->setLocked(true);
        }

        if ($signed) {
            $this->finish($request, RemoteSignRequest::STATE_SIGNED);
        } else {
            $failure = \is_string($result['failure'] ?? null) && $result['failure'] !== '' ? $result['failure'] : 'signing';
            $message = \is_string($result['message'] ?? null) ? $result['message'] : null;
            $this->finish($request, RemoteSignRequest::STATE_FAILED, $failure, $message);
        }
        $this->entityManager->flush();
    }

    public function cancel(RemoteSignRequest $request): bool
    {
        // Only a request the agent has not taken can be withdrawn; after that the token may already be signing.
        $won = $this->entityManager->createQuery(
            'UPDATE ' . RemoteSignRequest::class . ' r SET r.state = :cancelled WHERE r.id = :id AND r.state = :pending'
        )->execute(['cancelled' => RemoteSignRequest::STATE_CANCELLED, 'pending' => RemoteSignRequest::STATE_PENDING, 'id' => $request->getId()->toRfc4122()]);
        if ($won !== 1) {
            return false;
        }
        $this->entityManager->refresh($request);
        $this->finish($request, RemoteSignRequest::STATE_CANCELLED, 'cancelled', null);
        $this->entityManager->flush();

        return true;
    }

    /**
     * End a request: drop the PIN envelope, delete the files to sign, and for
     * anything but a signature also the signed copies. Writes the audit entry.
     * The caller flushes.
     */
    private function finish(RemoteSignRequest $request, string $state, ?string $failure = null, ?string $message = null): void
    {
        $request->finish($state, $failure, $message);
        foreach ($request->getDocuments() as $document) {
            if ($document->getInputPath() !== null) {
                $this->deleteQuietly($document->getInputPath());
                $document->setInputPath(null);
            }
            // Signed copies are kept only for a request that ended signed: nobody can download the rest.
            if ($state !== RemoteSignRequest::STATE_SIGNED && $document->getSignedPath() !== null) {
                $this->deleteQuietly($document->getSignedPath());
                $document->setSigned(null, null, null);
            }
        }

        $this->audit('remote_sign.' . $state, 'RemoteSignRequest', (string) $request->getId(), $request->getUser(), [
            'agent' => $request->getAgent()->getName(),
            'certificateId' => $request->getCertificateId(),
            'failure' => $failure,
            'documents' => array_map(static fn (RemoteSignDocument $d) => [
                'name' => $d->getName(),
                'sha256' => $d->getSha256(),
                'outcome' => $d->getOutcome(),
                'signedSha256' => $d->getSignedSha256(),
            ], $request->getDocuments()->toArray()),
        ], $request->getClientIp(), $request->getClientUserAgent(), false);
    }

    /** Remove signed copies and rows older than the retention window. Returns the number of requests removed. */
    public function purge(?\DateTimeImmutable $before = null, int $limit = 500): int
    {
        $before ??= new \DateTimeImmutable('-' . self::SIGNED_RETENTION_DAYS . ' days');
        $old = $this->requests->createQueryBuilder('r')
            ->andWhere('r.createdAt < :before')->setParameter('before', $before)
            ->andWhere('r.state NOT IN (:open)')->setParameter('open', RemoteSignRequest::OPEN_STATES)
            ->setMaxResults($limit)
            ->getQuery()->getResult();

        foreach ($old as $request) {
            /** @var RemoteSignRequest $request */
            foreach ($request->getDocuments() as $document) {
                foreach ([$document->getInputPath(), $document->getSignedPath()] as $path) {
                    if ($path !== null) {
                        $this->deleteQuietly($path);
                    }
                }
            }
            $this->entityManager->remove($request);
        }
        $this->entityManager->flush();

        return \count($old);
    }

    /** @return RemoteSignRequest[] */
    private function openRequestsOf(RemoteSigningAgent $agent): array
    {
        return $this->requests->createQueryBuilder('r')
            ->andWhere('r.agent = :agent')->setParameter('agent', $agent)
            ->andWhere('r.state IN (:states)')->setParameter('states', RemoteSignRequest::OPEN_STATES)
            ->getQuery()->getResult();
    }

    private function deleteQuietly(string $path): void
    {
        try {
            $this->platformStorage->delete($path);
        } catch (\Throwable $e) {
            $this->logger->warning('Remote signing: could not delete a file', ['path' => $path, 'error' => $e->getMessage()]);
        }
    }

    private function audit(string $action, string $entityType, string $entityId, ?User $user, array $changes, ?string $ip = null, ?string $userAgent = null, bool $flush = true): void
    {
        $log = new AuditLog();
        $log->setAction(mb_substr($action, 0, 50));
        $log->setEntityType($entityType);
        $log->setEntityId($entityId);
        $log->setChanges($changes);
        $log->setUser($user);
        $log->setIpAddress($ip);
        $log->setUserAgent($userAgent === null ? null : mb_substr($userAgent, 0, 500));
        $log->setSource('remote-signing');
        $this->entityManager->persist($log);
        if ($flush) {
            $this->entityManager->flush();
        }
    }
}
