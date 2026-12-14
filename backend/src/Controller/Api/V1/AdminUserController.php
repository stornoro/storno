<?php

namespace App\Controller\Api\V1;

use App\Entity\AnafToken;
use App\Entity\ApiToken;
use App\Entity\AuditLog;
use App\Entity\Company;
use App\Entity\LoginHistory;
use App\Entity\OAuth2Client;
use App\Entity\OrganizationMembership;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Entity\UserPasskey;
use App\Repository\UserBackupCodeRepository;
use App\Repository\UserRepository;
use App\Service\Admin\AdminUserDirectory;
use App\Service\Audit\AuditSource;
use App\Security\PasswordLockGuard;
use App\Service\Auth\PasswordResetSender;
use App\Service\Auth\SessionRevoker;
use App\Service\Export\CsvCell;
use App\Service\Export\StreamedExportFactory;
use App\Service\MfaService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * The super admin's user file and the actions that help a locked-out or compromised user.
 * The paginated list stays in AdminController::users; it shares AdminUserDirectory with the export.
 */
#[Route('/api/v1/admin/users')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class AdminUserController extends AbstractController
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const EXPORT_BATCH = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly UserBackupCodeRepository $backupCodeRepository,
        private readonly AdminUserDirectory $directory,
        private readonly MfaService $mfaService,
        private readonly PasswordResetSender $passwordResetSender,
        private readonly SessionRevoker $sessionRevoker,
        #[Autowire(param: 'lexik_jwt_authentication.token_ttl')]
        private readonly int $jwtTtl,
    ) {}

    #[Route('/export', methods: ['GET'], priority: 10)]
    public function export(Request $request, StreamedExportFactory $streamedExport): Response
    {
        try {
            $qb = $this->directory->buildQuery($request->query);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $directory = $this->directory;
        $em = $this->entityManager;
        $rows = StreamedExportFactory::prime((static function () use ($qb, $directory, $em): \Generator {
            $offset = 0;
            do {
                $users = (clone $qb)
                    ->setFirstResult($offset)
                    ->setMaxResults(self::EXPORT_BATCH)
                    ->getQuery()
                    ->getResult();
                $organizations = $directory->organizationsByUser($users);

                foreach ($users as $u) {
                    $orgs = $organizations[(string) $u->getId()] ?? [];
                    yield CsvCell::neutralizeRow([
                        (string) $u->getId(),
                        $u->getEmail(),
                        $u->getFirstName(),
                        $u->getLastName(),
                        $u->getPhone(),
                        AdminUserDirectory::isSuperAdmin($u) ? 'super_admin' : 'user',
                        $u->isActive() ? '1' : '0',
                        $u->isEmailVerified() ? '1' : '0',
                        $u->getCreatedAt()?->format('c'),
                        $u->getLastConnectedAt()?->format('c'),
                        implode('; ', array_map(static fn (array $o) => (string) $o['name'], $orgs)),
                        implode('; ', array_map(static fn (array $o) => $o['plan'], $orgs)),
                        implode('; ', array_map(static fn (array $o) => $o['role'], $orgs)),
                    ]);
                }

                $offset += self::EXPORT_BATCH;
                $em->clear();
            } while (\count($users) === self::EXPORT_BATCH);
        })());

        return $streamedExport->csv(
            sprintf('users-%s.csv', date('Y-m-d')),
            ['id', 'email', 'firstName', 'lastName', 'phone', 'role', 'active', 'emailVerified', 'createdAt', 'lastConnectedAt', 'organizations', 'plans', 'organizationRoles'],
            $rows,
        );
    }

    #[Route('/{id}', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function detail(string $id): JsonResponse
    {
        $user = $this->userRepository->find(Uuid::fromString($id));
        if (!$user) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        /** @var list<OrganizationMembership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()
            ->select('m', 'o')
            ->from(OrganizationMembership::class, 'm')
            ->join('m.organization', 'o')
            ->where('m.user = :user')
            ->setParameter('user', $user)
            ->orderBy('m.joinedAt', 'ASC')
            ->getQuery()
            ->getResult();

        $organizations = [];
        $organizationIds = [];
        foreach ($memberships as $m) {
            $org = $m->getOrganization();
            $organizationIds[] = (string) $org->getId();
            $organizations[] = [
                'id' => (string) $org->getId(),
                'name' => $org->getName(),
                'plan' => $org->getPlan(),
                'role' => $m->getRole()->value,
                'membershipActive' => $m->isActive(),
                'organizationActive' => $org->isActive(),
                'subscriptionStatus' => $org->getSubscriptionStatus(),
                'trialEndsAt' => $org->getTrialEndsAt()?->format('c'),
                'joinedAt' => $m->getJoinedAt()->format('c'),
            ];
        }

        return $this->json(AdminUserDirectory::baseFields($user) + [
            'locale' => $user->getLocale(),
            'timezone' => $user->getTimezone(),
            'deletedAt' => $user->getDeletedAt()?->format('c'),
            'organizations' => $organizations,
            'companies' => $this->companies($organizationIds),
            'security' => $this->security($user),
            'devices' => $this->devices($user),
            'apiTokens' => $this->apiTokens($user),
            'oauthClients' => $this->oauthClients($user, $organizationIds),
            'activeRefreshTokens' => $this->countActiveRefreshTokens($user),
            'anafTokens' => $this->anafTokens($user),
            'recentLogins' => $this->recentLogins($user),
            'recentAuditLogs' => $this->recentAuditLogs($user),
            'jwtTtlSeconds' => $this->jwtTtl,
        ]);
    }

    #[Route('/{id}/reset-2fa', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function resetTwoFactor(string $id, Request $request): JsonResponse
    {
        $target = $this->findTarget($id);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        $body = json_decode($request->getContent(), true);
        $removePasskeys = \is_array($body) && ($body['passkeys'] ?? false) === true;

        $hadTotp = $target->getTotpSecret() !== null;
        $backupCodes = $this->backupCodeRepository->countUnusedByUser($target);

        $this->mfaService->disableTotp($target);

        $passkeysRemoved = 0;
        if ($removePasskeys) {
            foreach ($target->getPasskeys()->toArray() as $passkey) {
                $target->removePasskey($passkey);
                $this->entityManager->remove($passkey);
                ++$passkeysRemoved;
            }
        }

        $this->audit('admin.reset_2fa', $target, $request, [
            'totpRemoved' => $hadTotp,
            'backupCodesRemoved' => $backupCodes,
            'passkeysRemoved' => $passkeysRemoved,
        ]);

        return $this->json([
            'twoFactorEnabled' => false,
            'totpRemoved' => $hadTotp,
            'backupCodesRemoved' => $backupCodes,
            'passkeysRemoved' => $passkeysRemoved,
            'passkeysRemaining' => $target->getPasskeys()->count(),
        ]);
    }

    #[Route('/{id}/revoke-sessions', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function revokeSessions(string $id, Request $request): JsonResponse
    {
        $target = $this->findTarget($id);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        $deleted = $this->sessionRevoker->revoke($target);
        $this->entityManager->flush();

        // A JWT that carries the session version is refused from now on. One issued by a release older
        // than that claim has none and stays valid until it expires, so the response still names that time.
        $jwtValidUntil = (new \DateTimeImmutable())->modify(sprintf('+%d seconds', $this->jwtTtl));

        $this->audit('admin.revoke_sessions', $target, $request, [
            'refreshTokensRevoked' => $deleted,
        ]);

        return $this->json([
            'refreshTokensRevoked' => $deleted,
            'jwtTtlSeconds' => $this->jwtTtl,
            'issuedJwtsValidUntil' => $jwtValidUntil->format('c'),
        ]);
    }

    #[Route('/{id}/api-tokens/{tokenId}/revoke', methods: ['POST'], requirements: ['id' => self::UUID, 'tokenId' => self::UUID])]
    public function revokeApiToken(string $id, string $tokenId, Request $request): JsonResponse
    {
        $target = $this->findTarget($id);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        $apiToken = $this->entityManager->getRepository(ApiToken::class)->find(Uuid::fromString($tokenId));
        if (!$apiToken || !$apiToken->getUser()?->getId()->equals($target->getId())) {
            return $this->json(['error' => 'API token not found.'], Response::HTTP_NOT_FOUND);
        }

        if ($apiToken->isRevoked()) {
            return $this->json([
                'id' => (string) $apiToken->getId(),
                'revokedAt' => $apiToken->getRevokedAt()?->format('c'),
                'alreadyRevoked' => true,
            ]);
        }

        // Same effect as the owner's DELETE /api/v1/api-tokens/{uuid}.
        $apiToken->setRevokedAt(new \DateTimeImmutable());

        $this->audit('admin.revoke_api_token', $target, $request, [
            'apiTokenId' => (string) $apiToken->getId(),
            'apiTokenName' => $apiToken->getName(),
        ]);

        return $this->json([
            'id' => (string) $apiToken->getId(),
            'revokedAt' => $apiToken->getRevokedAt()?->format('c'),
            'alreadyRevoked' => false,
        ]);
    }

    #[Route('/{id}/send-password-reset', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function sendPasswordReset(string $id, Request $request): JsonResponse
    {
        $target = $this->findTarget($id);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        // The public flow skips these users silently; the admin gets told why.
        if (!$target->isActive() || $target->getDeletedAt() !== null) {
            return $this->json(['error' => 'User is inactive or deleted.'], Response::HTTP_CONFLICT);
        }

        if ($target->isPasswordLocked()) {
            return $this->json([
                'error' => 'The password of this user is locked. Unlock it with app:user:lock-password --unlock, or rotate it with app:user:change-password.',
                'code' => PasswordLockGuard::CODE,
            ], Response::HTTP_CONFLICT);
        }

        $this->passwordResetSender->send($target);

        $this->audit('admin.send_password_reset', $target, $request, []);

        return $this->json(['sent' => true]);
    }

    /**
     * Loads the target of a security action. Same rule as impersonation for other super
     * admins (403), but acting on yourself is allowed.
     */
    private function findTarget(string $id): User|JsonResponse
    {
        /** @var User $admin */
        $admin = $this->getUser();

        $target = $this->userRepository->find(Uuid::fromString($id));
        if (!$target) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$target->getId()->equals($admin->getId()) && AdminUserDirectory::isSuperAdmin($target)) {
            return $this->json(['error' => 'Cannot act on another super admin.'], Response::HTTP_FORBIDDEN);
        }

        return $target;
    }

    private function audit(string $action, User $target, Request $request, array $details): void
    {
        /** @var User $admin */
        $admin = $this->getUser();

        $auditLog = new AuditLog();
        $auditLog->setAction($action);
        $auditLog->setEntityType('User');
        $auditLog->setEntityId((string) $target->getId());
        $auditLog->setChanges([
            'adminId' => (string) $admin->getId(),
            'adminEmail' => $admin->getEmail(),
            'targetEmail' => $target->getEmail(),
        ] + $details);
        $auditLog->setUser($admin);
        $auditLog->setIpAddress($request->getClientIp());
        $auditLog->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 500));
        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();
    }

    /**
     * @param list<string> $organizationIds
     */
    private function companies(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.id', 'c.name', 'c.cif', 'IDENTITY(c.organization) AS organizationId')
            ->from(Company::class, 'c')
            ->where('c.organization IN (:orgs)')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('orgs', $organizationIds)
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $r) => [
            'id' => (string) $r['id'],
            'name' => $r['name'],
            'cif' => (string) $r['cif'],
            'organizationId' => (string) $r['organizationId'],
        ], $rows);
    }

    private function security(User $user): array
    {
        $passkeys = $this->entityManager->getRepository(UserPasskey::class)->findBy(['user' => $user], ['createdAt' => 'ASC']);

        $methods = [];
        if ($user->getPassword() !== null && $user->getPassword() !== '') {
            $methods[] = 'password';
        }
        if ($user->getGoogleId()) {
            $methods[] = 'google';
        }
        if ($user->getAppleId()) {
            $methods[] = 'apple';
        }
        if ($user->getMicrosoftId()) {
            $methods[] = 'microsoft';
        }
        if ($passkeys !== []) {
            $methods[] = 'passkey';
        }

        $totp = $user->getTotpSecret();

        return [
            'twoFactorEnabled' => $user->isMfaEnabled(),
            'totpCreatedAt' => $totp?->isVerified() ? $totp->getCreatedAt()?->format('c') : null,
            'totpLastUsedAt' => $totp?->isVerified() ? $totp->getLastUsedAt()?->format('c') : null,
            'backupCodesRemaining' => $this->backupCodeRepository->countUnusedByUser($user),
            'passkeyCount' => \count($passkeys),
            'passkeys' => array_map(static fn (UserPasskey $p) => [
                'id' => (string) $p->getId(),
                'name' => $p->getName(),
                'createdAt' => $p->getCreatedAt()?->format('c'),
                'lastUsedAt' => $p->getLastUsedAt()?->format('c'),
            ], $passkeys),
            'signInMethods' => $methods,
        ];
    }

    private function devices(User $user): array
    {
        $devices = $this->entityManager->getRepository(UserDevice::class)->findBy(['user' => $user], ['createdAt' => 'DESC']);

        return array_map(static fn (UserDevice $d) => [
            'id' => (string) $d->getId(),
            'platform' => $d->getPlatform(),
            'createdAt' => $d->getCreatedAt()?->format('c'),
            'lastSeenAt' => $d->getLastUsedAt()?->format('c'),
            'hasPushToken' => (string) $d->getToken() !== '',
        ], $devices);
    }

    private function apiTokens(User $user): array
    {
        $tokens = $this->entityManager->getRepository(ApiToken::class)->findBy(['user' => $user], ['createdAt' => 'DESC']);

        return array_map(static fn (ApiToken $t) => [
            'id' => (string) $t->getId(),
            'name' => $t->getName(),
            'tokenPrefix' => $t->getTokenPrefix(),
            'scopes' => $t->getScopes(),
            'organizationId' => $t->getOrganization() ? (string) $t->getOrganization()->getId() : null,
            'createdAt' => $t->getCreatedAt()?->format('c'),
            'lastUsedAt' => $t->getLastUsedAt()?->format('c'),
            'expiresAt' => $t->getExpireAt()?->format('c'),
            'revokedAt' => $t->getRevokedAt()?->format('c'),
        ], $tokens);
    }

    /**
     * @param list<string> $organizationIds
     */
    private function oauthClients(User $user, array $organizationIds): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(OAuth2Client::class, 'c')
            ->where('c.createdBy = :user')
            ->setParameter('user', $user)
            ->orderBy('c.createdAt', 'DESC');
        if ($organizationIds !== []) {
            $qb->orWhere('c.organization IN (:orgs)')->setParameter('orgs', $organizationIds);
        }

        return array_map(static fn (OAuth2Client $c) => [
            'id' => (string) $c->getId(),
            'name' => $c->getName(),
            'clientId' => $c->getClientId(),
            'clientType' => $c->getClientType(),
            'scopes' => $c->getScopes(),
            'organizationId' => (string) $c->getOrganization()?->getId(),
            'createdByThisUser' => $c->getCreatedBy()?->getId()->equals($user->getId()) ?? false,
            'isActive' => $c->getIsActive(),
            'createdAt' => $c->getCreatedAt()?->format('c'),
            'revokedAt' => $c->getRevokedAt()?->format('c'),
        ], $qb->getQuery()->getResult());
    }

    private function countActiveRefreshTokens(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM refresh_token WHERE username = ? AND valid > ?',
            [$user->getUserIdentifier(), (new \DateTimeImmutable())->format('Y-m-d H:i:s')],
        );
    }

    private function anafTokens(User $user): array
    {
        $tokens = $this->entityManager->getRepository(AnafToken::class)->findBy(['user' => $user], ['createdAt' => 'DESC']);

        return array_map(static fn (AnafToken $t) => [
            'id' => (string) $t->getId(),
            'label' => $t->getLabel(),
            'createdAt' => $t->getCreatedAt()?->format('c'),
            'expireAt' => $t->getExpireAt()?->format('c'),
            'lastUsedAt' => $t->getLastUsedAt()?->format('c'),
            'expired' => $t->isExpired(),
            'exclusive' => $t->isExclusive(),
            'validatedCifs' => $t->getValidatedCifs() ?? [],
        ], $tokens);
    }

    private function recentLogins(User $user): array
    {
        $rows = $this->entityManager->getRepository(LoginHistory::class)->findBy(['user' => $user], ['date' => 'DESC', 'id' => 'DESC'], 20);

        return array_map(static fn (LoginHistory $l) => [
            'at' => $l->getDate()?->format('c'),
            'ipAddress' => $l->getIpAddress(),
            'device' => $l->getDevice(),
        ], $rows);
    }

    private function recentAuditLogs(User $user): array
    {
        $rows = $this->entityManager->getRepository(AuditLog::class)->findBy(['user' => $user], ['createdAt' => 'DESC'], 20);

        return array_map(static fn (AuditLog $a) => [
            'id' => (string) $a->getId(),
            'action' => $a->getAction(),
            'entityType' => $a->getEntityType(),
            'entityId' => $a->getEntityId(),
            'changes' => $a->getChanges(),
            'ipAddress' => $a->getIpAddress(),
            'userAgent' => $a->getUserAgent(),
            'source' => AuditSource::describe($a->getSource() ?? AuditSource::fromUserAgent($a->getUserAgent())),
            'createdAt' => $a->getCreatedAt()->format('c'),
        ], $rows);
    }
}
