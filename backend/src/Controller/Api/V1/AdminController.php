<?php

namespace App\Controller\Api\V1;

use App\Entity\AppVersionOverride;
use App\Entity\AuditLog;
use App\Message\BroadcastVersionGateMessage;
use App\Entity\EmailLog;
use App\Entity\Organization;
use App\Entity\User;
use App\Message\SendEmailConfirmationMessage;
use App\Constants\Pagination;
use App\Repository\AppVersionOverrideRepository;
use App\Repository\CompanyRepository;
use App\Repository\EmailLogRepository;
use App\Repository\OrganizationRepository;
use App\Repository\UserRepository;
use App\Service\AdminMetricsService;
use App\Service\Audit\AuditSource;
use App\Service\LicenseManager;
use App\Service\VersionGateService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1/admin')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class AdminController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly OrganizationRepository $organizationRepository,
        private readonly CompanyRepository $companyRepository,
        private readonly EmailLogRepository $emailLogRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly LicenseManager $licenseManager,
        private readonly AdminMetricsService $adminMetricsService,
        private readonly JWTTokenManagerInterface $jwtManager,
        private readonly SerializerInterface $serializer,
        private readonly \App\Service\OutboundEmailGuard $emailGuard,
        private readonly \App\Service\EmailReputationMonitor $reputationMonitor,
    ) {}

    #[Route('/stats', methods: ['GET'])]
    public function stats(): JsonResponse
    {
        $users = (int) $this->entityManager->createQuery('SELECT COUNT(u.id) FROM App\Entity\User u')->getSingleScalarResult();
        $organizations = (int) $this->entityManager->createQuery('SELECT COUNT(o.id) FROM App\Entity\Organization o')->getSingleScalarResult();
        $companies = (int) $this->entityManager->createQuery('SELECT COUNT(c.id) FROM App\Entity\Company c')->getSingleScalarResult();

        return $this->json([
            'users' => $users,
            'organizations' => $organizations,
            'companies' => $companies,
        ]);
    }

    #[Route('/users', methods: ['GET'])]
    public function users(Request $request, \App\Service\Admin\AdminUserDirectory $directory): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));

        try {
            $qb = $directory->buildQuery($request->query);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $total = (int) (clone $qb)->select('COUNT(u.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

        $users = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $organizations = $directory->organizationsByUser($users);

        return $this->json([
            'data' => array_map(fn (User $u) => $this->serializeUser($u) + [
                'organizations' => $organizations[(string) $u->getId()] ?? [],
            ], $users),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    // GET /users/{id} lives in AdminUserController.

    #[Route('/users/{id}/toggle-active', methods: ['POST'])]
    public function toggleActive(string $id): JsonResponse
    {
        $user = $this->userRepository->find(Uuid::fromString($id));
        if (!$user) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        $user->setActive(!$user->isActive());
        $this->entityManager->flush();

        return $this->json([
            'active' => $user->isActive(),
            'message' => $user->isActive() ? 'User activated.' : 'User deactivated.',
        ]);
    }

    #[Route('/users/{id}/verify-email', methods: ['POST'])]
    public function verifyEmail(string $id): JsonResponse
    {
        $user = $this->userRepository->find(Uuid::fromString($id));
        if (!$user) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        $user->setEmailVerified(true);
        $this->entityManager->flush();

        return $this->json(['message' => 'Email verified.']);
    }

    #[Route('/users/{id}/resend-confirmation', methods: ['POST'])]
    public function resendConfirmation(string $id): JsonResponse
    {
        $user = $this->userRepository->find(Uuid::fromString($id));
        if (!$user) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        if ($user->isEmailVerified()) {
            return $this->json(['error' => 'Email already verified.'], Response::HTTP_BAD_REQUEST);
        }

        $this->messageBus->dispatch(new SendEmailConfirmationMessage((string) $user->getId()));

        return $this->json(['message' => 'Confirmation email sent.']);
    }

    #[Route('/organizations', methods: ['GET'])]
    public function organizations(Request $request, \App\Service\Admin\AdminOrganizationDirectory $directory): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));

        try {
            $qb = $directory->buildQuery($request->query);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        // Count must reuse the filtered builder, otherwise pagination shows
        // the wrong total when the user is searching. Clone before
        // setFirstResult so the count query stays unpaginated; reset orderBy
        // because COUNT(...) doesn't allow ORDER BY against an aggregate.
        $countQb = (clone $qb)
            ->select('COUNT(o.id)')
            ->resetDQLPart('orderBy');
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        // No fetch-join here on purpose: combining setFirstResult/setMaxResults
        // with collection joins makes Doctrine paginate by SQL row, not by
        // root entity, which silently truncates pages. Counts, owners, usage
        // and licences come from grouped queries over the page instead.
        $organizations = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $extras = $directory->pageExtras($organizations);

        return $this->json([
            'data' => array_map(function (Organization $o) use ($extras) {
                $extra = $extras[(string) $o->getId()];

                return [
                    'id' => (string) $o->getId(),
                    'name' => $o->getName(),
                    'slug' => $o->getSlug(),
                    'plan' => $o->getPlan(),
                    'effectivePlan' => $this->licenseManager->getEffectivePlan($o),
                    'isActive' => $o->isActive(),
                    'memberCount' => $extra['memberCount'],
                    'companyCount' => $extra['companyCount'],
                    'maxUsers' => $this->licenseManager->getMaxUsers($o),
                    'maxCompanies' => $this->licenseManager->getMaxCompanies($o),
                    'ownerEmail' => $extra['ownerEmail'],
                    'invoiceUsage' => [
                        'used' => $extra['invoicesThisMonth'],
                        'limit' => $this->licenseManager->getMaxInvoicesPerMonth($o),
                    ],
                    'subscriptionStatus' => $o->getSubscriptionStatus(),
                    'cancelAtPeriodEnd' => $o->isCancelAtPeriodEnd(),
                    'currentPeriodEnd' => $o->getCurrentPeriodEnd()?->format('c'),
                    'dunningFailedAt' => \App\Service\Admin\AdminOrganizationDirectory::dunningState($o)['failedAt'],
                    'earlyAdopterDiscount' => $o->hasEarlyAdopterDiscount(),
                    'hasLicenseKey' => $extra['hasLicenseKey'],
                    'trialEndsAt' => $o->getTrialEndsAt()?->format('c'),
                    'createdAt' => $o->getCreatedAt()?->format('c'),
                ];
            }, $organizations),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    #[Route('/organizations/{id}', methods: ['GET'], requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    public function organizationDetail(
        string $id,
        \App\Service\Admin\AdminOrganizationDirectory $directory,
        \App\Service\UsageTrackingService $usageTracking,
    ): JsonResponse {
        $org = $this->organizationRepository->find(Uuid::fromString($id));
        if (!$org) {
            return $this->json(['error' => 'Organization not found.'], Response::HTTP_NOT_FOUND);
        }

        $members = [];
        foreach ($org->getMemberships() as $m) {
            $u = $m->getUser();
            $members[] = [
                'id' => (string) $m->getId(),
                'userId' => $u ? (string) $u->getId() : null,
                'email' => $u?->getEmail(),
                'fullName' => $u?->getFullName(),
                'role' => $m->getRole()->value,
                'isActive' => $m->isActive(),
                'joinedAt' => $m->getJoinedAt()->format('c'),
            ];
        }

        $companies = [];
        foreach ($org->getCompanies() as $c) {
            $companies[] = [
                'id' => (string) $c->getId(),
                'name' => $c->getName(),
                'cif' => $c->getCif(),
                'city' => $c->getCity(),
                'createdAt' => $c->getCreatedAt()?->format('c'),
            ];
        }

        return $this->json([
            'id' => (string) $org->getId(),
            'name' => $org->getName(),
            'slug' => $org->getSlug(),
            'plan' => $org->getPlan(),
            'effectivePlan' => $this->licenseManager->getEffectivePlan($org),
            'isActive' => $org->isActive(),
            'maxUsers' => $this->licenseManager->getMaxUsers($org),
            'maxCompanies' => $this->licenseManager->getMaxCompanies($org),
            'ownerEmail' => $directory->ownerEmails([(string) $org->getId()])[(string) $org->getId()] ?? null,
            'usage' => $usageTracking->getUsagePercentage($org),
            'stripeCustomerId' => $org->getStripeCustomerId(),
            'stripeSubscriptionId' => $org->getStripeSubscriptionId(),
            'stripePriceId' => $org->getStripePriceId(),
            'subscriptionStatus' => $org->getSubscriptionStatus(),
            'currentPeriodEnd' => $org->getCurrentPeriodEnd()?->format('c'),
            'cancelAtPeriodEnd' => $org->isCancelAtPeriodEnd(),
            'billingInterval' => AdminMetricsService::resolveBillingInterval(
                $org->getSettings(),
                $org->getCurrentPeriodEnd(),
                $org->getSubscriptionStatus(),
                new \DateTimeImmutable(),
            ),
            'earlyAdopterDiscount' => $org->hasEarlyAdopterDiscount(),
            'dunning' => \App\Service\Admin\AdminOrganizationDirectory::dunningState($org),
            'email' => $this->emailState($org),
            'licenseKeys' => $directory->licenseKeys($org),
            'trialEndsAt' => $org->getTrialEndsAt()?->format('c'),
            'createdAt' => $org->getCreatedAt()?->format('c'),
            'members' => $members,
            'companies' => $companies,
        ]);
    }

    #[Route('/organizations/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    public function updateOrganization(string $id, Request $request): JsonResponse
    {
        $org = $this->organizationRepository->find(Uuid::fromString($id));
        if (!$org) {
            return $this->json(['error' => 'Organization not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            $data = [];
        }

        $settablePlans = \App\Service\Admin\AdminOrganizationDirectory::SETTABLE_PLANS;
        if (isset($data['plan']) && !\in_array($data['plan'], $settablePlans, true)) {
            return $this->json(['error' => 'Invalid plan. Allowed: ' . implode(', ', $settablePlans)], Response::HTTP_BAD_REQUEST);
        }

        $trialEndsAt = $org->getTrialEndsAt();
        if (\array_key_exists('trialEndsAt', $data)) {
            try {
                $trialEndsAt = $data['trialEndsAt'] === null
                    ? null
                    : \App\Service\Admin\AdminOrganizationDirectory::parseTrialEndsAt($data['trialEndsAt']);
            } catch (\InvalidArgumentException $e) {
                return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
            }
        }

        // Daily cap on document emails: null goes back to the plan default
        $setEmailLimit = \array_key_exists('emailDailyLimit', $data);
        $emailLimit = null;
        if ($setEmailLimit && $data['emailDailyLimit'] !== null) {
            $emailLimit = filter_var($data['emailDailyLimit'], FILTER_VALIDATE_INT);
            $ceiling = $this->emailGuard->getDailyLimitCeiling($org);
            if ($emailLimit === false || $emailLimit < 1) {
                return $this->json(['error' => 'emailDailyLimit must be a positive integer or null.'], Response::HTTP_BAD_REQUEST);
            }
            if ($emailLimit > $ceiling) {
                return $this->json([
                    'error' => $this->emailGuard->usesOwnSender($org)
                        ? sprintf('emailDailyLimit cannot exceed %d.', $ceiling)
                        : sprintf('The platform sender carries at most %d emails a day per organization. Above that, the organization sends through its own SMTP server (Business plan, email settings).', $ceiling),
                    'code' => 'EMAIL_OWN_SENDER_REQUIRED',
                    'ceiling' => $ceiling,
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $before = [
            'plan' => $org->getPlan(),
            'isActive' => $org->isActive(),
            'trialEndsAt' => $org->getTrialEndsAt()?->format('c'),
            'emailDailyLimit' => $org->getEmailDailyLimitOverride(),
            'emailSendingPaused' => $org->isEmailSendingPaused(),
        ];

        if (isset($data['plan'])) {
            $org->setPlan($data['plan']);
        }

        if (isset($data['isActive'])) {
            $org->setIsActive((bool) $data['isActive']);
        }

        $org->setTrialEndsAt($trialEndsAt);

        if ($setEmailLimit) {
            $org->setEmailDailyLimitOverride($emailLimit === null ? null : (int) $emailLimit);
        }

        if (isset($data['emailSendingPaused'])) {
            $pause = (bool) $data['emailSendingPaused'];
            if ($pause && !$org->isEmailSendingPaused()) {
                $org->pauseEmailSending('Paused by an administrator.');
            } elseif (!$pause && $org->isEmailSendingPaused()) {
                // Resuming also restarts the bounce and complaint count from now
                $org->resumeEmailSending();
            }
        }

        $after = [
            'plan' => $org->getPlan(),
            'isActive' => $org->isActive(),
            'trialEndsAt' => $org->getTrialEndsAt()?->format('c'),
            'emailDailyLimit' => $org->getEmailDailyLimitOverride(),
            'emailSendingPaused' => $org->isEmailSendingPaused(),
        ];

        $changes = [];
        foreach ($after as $field => $value) {
            if ($before[$field] !== $value) {
                $changes[$field] = ['old' => $before[$field], 'new' => $value];
            }
        }

        if ($changes !== []) {
            /** @var User $admin */
            $admin = $this->getUser();

            $auditLog = new AuditLog();
            $auditLog->setAction('admin.update_organization');
            $auditLog->setEntityType('Organization');
            $auditLog->setEntityId((string) $org->getId());
            $auditLog->setChanges($changes + [
                'adminId' => (string) $admin->getId(),
                'adminEmail' => $admin->getEmail(),
            ]);
            $auditLog->setUser($admin);
            $auditLog->setIpAddress($request->getClientIp());
            $auditLog->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 500));
            $this->entityManager->persist($auditLog);
        }

        $this->entityManager->flush();

        // What the UI should tell the admin: Stripe owns the plan of a subscribed organization,
        // and a stored plan that the subscription state does not grant has no effect.
        $effectivePlan = $this->licenseManager->getEffectivePlan($org);
        $warnings = [];
        if ($org->getStripeSubscriptionId() !== null) {
            $warnings[] = 'stripe_managed';
        }
        if (\in_array($org->getPlan(), LicenseManager::ALL_PLANS, true) && $effectivePlan !== $org->getPlan()) {
            $warnings[] = 'plan_not_effective';
        }

        return $this->json([
            'message' => 'Organization updated.',
            'plan' => $org->getPlan(),
            'effectivePlan' => $effectivePlan,
            'maxUsers' => $this->licenseManager->getMaxUsers($org),
            'maxCompanies' => $this->licenseManager->getMaxCompanies($org),
            'isActive' => $org->isActive(),
            'trialEndsAt' => $org->getTrialEndsAt()?->format('c'),
            'email' => $this->emailState($org),
            'changes' => $changes,
            'warnings' => $warnings,
        ]);
    }

    /** Document email limits and standing of an organization, for the admin page. */
    private function emailState(\App\Entity\Organization $org): array
    {
        $counts = $this->emailLogRepository->reputationCounts($org, $this->reputationMonitor->windowStart($org));

        return [
            'dailyLimit' => $this->emailGuard->getDailyLimit($org),
            'dailyLimitOverride' => $org->getEmailDailyLimitOverride(),
            'planDailyLimit' => $this->emailGuard->getPlanDailyLimit($org),
            'dailyLimitCeiling' => $this->emailGuard->getDailyLimitCeiling($org),
            'sentLast24h' => $this->emailGuard->countSentLast24h($org),
            'ownSender' => $this->emailGuard->usesOwnSender($org),
            'paused' => $org->isEmailSendingPaused(),
            'pausedAt' => $org->getEmailSendingPausedAt()?->format('c'),
            'pausedReason' => $org->getEmailSendingPausedReason(),
            'resumedAt' => $org->getEmailSendingResumedAt()?->format('c'),
            'reputation' => $counts + ['windowDays' => \App\Service\EmailReputationMonitor::WINDOW_DAYS],
        ];
    }

    #[Route('/organizations/{id}/toggle-active', methods: ['POST'], requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    public function toggleOrganizationActive(string $id): JsonResponse
    {
        $org = $this->organizationRepository->find(Uuid::fromString($id));
        if (!$org) {
            return $this->json(['error' => 'Organization not found.'], Response::HTTP_NOT_FOUND);
        }

        $org->setIsActive(!$org->isActive());
        $this->entityManager->flush();

        return $this->json([
            'isActive' => $org->isActive(),
            'message' => $org->isActive() ? 'Organization reactivated.' : 'Organization suspended.',
        ]);
    }

    #[Route('/metrics', methods: ['GET'])]
    public function metrics(): JsonResponse
    {
        return $this->json($this->adminMetricsService->getAllMetrics());
    }

    #[Route('/revenue', methods: ['GET'])]
    public function revenue(): JsonResponse
    {
        $totalOrgs = (int) $this->entityManager->createQuery('SELECT COUNT(o.id) FROM App\Entity\Organization o')->getSingleScalarResult();

        // Local trials (trialEndsAt), not Stripe `trialing` subscriptions: those are in `trialing`.
        $trialCount = (int) $this->entityManager->createQuery(
            "SELECT COUNT(o.id) FROM App\Entity\Organization o WHERE o.trialEndsAt IS NOT NULL AND o.trialEndsAt > :now"
        )->setParameter('now', new \DateTimeImmutable())->getSingleScalarResult();

        // Plan distribution
        $planRows = $this->entityManager->createQuery(
            'SELECT o.plan, COUNT(o.id) AS cnt FROM App\Entity\Organization o GROUP BY o.plan'
        )->getResult();

        $planDistribution = [];
        foreach ($planRows as $row) {
            $planDistribution[$row['plan']] = (int) $row['cnt'];
        }

        $revenue = $this->adminMetricsService->getRevenueSummary();

        // Recent subscriptions (last 10 orgs with a subscription)
        $recentOrgs = $this->entityManager->createQuery(
            "SELECT o FROM App\Entity\Organization o WHERE o.subscriptionStatus IS NOT NULL ORDER BY o.createdAt DESC"
        )->setMaxResults(10)->getResult();

        $recentSubscriptions = array_map(fn (Organization $o) => [
            'id' => (string) $o->getId(),
            'name' => $o->getName(),
            'plan' => $o->getPlan(),
            'subscriptionStatus' => $o->getSubscriptionStatus(),
            'createdAt' => $o->getCreatedAt()?->format('c'),
        ], $recentOrgs);

        return $this->json([
            'totalOrgs' => $totalOrgs,
            'trialCount' => $trialCount,
            'planDistribution' => $planDistribution,
            'recentSubscriptions' => $recentSubscriptions,
        ] + $revenue);
    }

    #[Route('/audit-logs', methods: ['GET'])]
    public function auditLogs(Request $request): JsonResponse
    {
        $page = $request->query->getInt('page', 1);
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));
        $search = $request->query->get('search');
        $action = $request->query->get('action');
        $entityType = trim((string) $request->query->get('entityType', ''));
        $exclude = self::parseExcludeList($request->query->get('exclude'));

        $qb = $this->entityManager->createQueryBuilder()
            ->select('a', 'u')
            ->from(AuditLog::class, 'a')
            ->leftJoin('a.user', 'u')
            ->orderBy('a.createdAt', 'DESC');

        if ($search) {
            $qb->andWhere('a.entityType LIKE :search OR a.entityId LIKE :search OR u.email LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        if ($action) {
            $qb->andWhere('a.action = :action')
                ->setParameter('action', $action);
        }

        if ($entityType !== '') {
            // Old rows carry the FQCN ("App\Entity\Invoice"), newer ones the short name.
            $qb->andWhere('a.entityType = :entityType OR a.entityType = :entityTypeFqcn')
                ->setParameter('entityType', $entityType)
                ->setParameter('entityTypeFqcn', 'App\\Entity\\' . $entityType);
        }

        // "exclude" hides the noise the admin already knows about: a comma-separated
        // list of user emails, plus the keyword "system" for rows without a user
        // (workers, webhooks, CLI). Rows without a user survive an email-only exclude.
        if ($exclude['system']) {
            $qb->andWhere('a.user IS NOT NULL');
        }
        if ($exclude['emails']) {
            $qb->andWhere('u.email IS NULL OR LOWER(u.email) NOT IN (:excludedEmails)')
                ->setParameter('excludedEmails', $exclude['emails']);
        }

        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();

        $logs = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $this->json([
            'data' => array_map(fn (AuditLog $log) => [
                'id' => (string) $log->getId(),
                'action' => $log->getAction(),
                'entityType' => $log->getEntityType(),
                'entityId' => $log->getEntityId(),
                'changes' => $log->getChanges(),
                'ipAddress' => $log->getIpAddress(),
                'userAgent' => $log->getUserAgent(),
                'source' => AuditSource::describe($log->getSource() ?? AuditSource::fromUserAgent($log->getUserAgent())),
                'user' => $log->getUser() ? [
                    'id' => (string) $log->getUser()->getId(),
                    'email' => $log->getUser()->getEmail(),
                    'fullName' => $log->getUser()->getFullName(),
                ] : null,
                'createdAt' => $log->getCreatedAt()->format('c'),
            ], $logs),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    /**
     * Who actually uses the platform: per-user activity aggregated from the audit
     * log over the last N days (events, active days, invoices created / issued),
     * so the admin can spot recurring invoicers instead of one-off sign-ups.
     */
    #[Route('/activity', methods: ['GET'])]
    public function activity(Request $request, Connection $connection): JsonResponse
    {
        $days = max(1, min(365, $request->query->getInt('days', 30)));
        $limit = Pagination::clamp($request->query->getInt('limit', 25));
        $exclude = self::parseExcludeList($request->query->get('exclude'));
        $since = (new \DateTimeImmutable("-{$days} days"))->setTime(0, 0)->format('Y-m-d H:i:s');

        $params = [
            'since' => $since,
            'invoice' => 'Invoice',
            'invoiceFqcn' => 'App\\Entity\\Invoice',
        ];
        $types = [];
        $where = 'a.created_at >= :since AND a.user_id IS NOT NULL';
        if ($exclude['emails']) {
            $where .= ' AND LOWER(u.email) NOT IN (:excludedEmails)';
            $params['excludedEmails'] = $exclude['emails'];
            $types['excludedEmails'] = \Doctrine\DBAL\ArrayParameterType::STRING;
        }

        $isInvoice = '(a.entity_type = :invoice OR a.entity_type = :invoiceFqcn)';
        $isIssued = "JSON_UNQUOTE(JSON_EXTRACT(a.changes, '$.status.new')) = 'issued'";

        $rows = $connection->fetchAllAssociative(
            "SELECT a.user_id,
                COUNT(*) AS events,
                COUNT(DISTINCT DATE(a.created_at)) AS active_days,
                MAX(a.created_at) AS last_active_at,
                SUM({$isInvoice} AND a.action = 'create') AS invoices_created,
                SUM({$isInvoice} AND a.action = 'update' AND {$isIssued}) AS invoices_issued,
                MAX(CASE WHEN {$isInvoice} THEN a.created_at END) AS last_invoice_at
            FROM audit_log a
            INNER JOIN user u ON u.id = a.user_id
            WHERE {$where}
            GROUP BY a.user_id
            ORDER BY invoices_issued DESC, invoices_created DESC, active_days DESC, events DESC
            LIMIT " . (int) $limit,
            $params,
            $types
        );

        $summary = $connection->fetchAssociative(
            "SELECT COUNT(DISTINCT a.user_id) AS active_users,
                SUM({$isInvoice} AND a.action = 'create') AS invoices_created,
                SUM({$isInvoice} AND a.action = 'update' AND {$isIssued}) AS invoices_issued
            FROM audit_log a
            INNER JOIN user u ON u.id = a.user_id
            WHERE {$where}",
            $params,
            $types
        ) ?: [];

        $userIds = array_map(fn (array $r) => Uuid::fromString($r['user_id']), $rows);
        $users = [];
        $orgsByUser = [];
        if ($userIds) {
            foreach ($this->userRepository->findBy(['id' => $userIds]) as $u) {
                $users[(string) $u->getId()] = $u;
            }
            $memberships = $this->entityManager->createQuery(
                'SELECT m, o, mu FROM App\Entity\OrganizationMembership m JOIN m.organization o JOIN m.user mu WHERE mu.id IN (:ids)'
            )->setParameter('ids', $userIds)->getResult();
            foreach ($memberships as $m) {
                $orgsByUser[(string) $m->getUser()->getId()][] = [
                    'id' => (string) $m->getOrganization()->getId(),
                    'name' => $m->getOrganization()->getName(),
                    'plan' => $m->getOrganization()->getPlan(),
                    'role' => $m->getRole()->value,
                ];
            }
        }

        $toIso = static fn (?string $dt): ?string => $dt ? (new \DateTimeImmutable($dt))->format('c') : null;

        return $this->json([
            'days' => $days,
            'since' => (new \DateTimeImmutable($since))->format('c'),
            'summary' => [
                'activeUsers' => (int) ($summary['active_users'] ?? 0),
                'invoicesCreated' => (int) ($summary['invoices_created'] ?? 0),
                'invoicesIssued' => (int) ($summary['invoices_issued'] ?? 0),
            ],
            'data' => array_values(array_filter(array_map(function (array $r) use ($users, $orgsByUser, $toIso): ?array {
                $u = $users[$r['user_id']] ?? null;
                if (!$u) {
                    return null;
                }

                return [
                    'user' => [
                        'id' => (string) $u->getId(),
                        'email' => $u->getEmail(),
                        'fullName' => $u->getFullName(),
                        'lastConnectedAt' => $u->getLastConnectedAt()?->format('c'),
                        'createdAt' => $u->getCreatedAt()?->format('c'),
                    ],
                    'organizations' => $orgsByUser[$r['user_id']] ?? [],
                    'events' => (int) $r['events'],
                    'activeDays' => (int) $r['active_days'],
                    'invoicesCreated' => (int) $r['invoices_created'],
                    'invoicesIssued' => (int) $r['invoices_issued'],
                    'lastActiveAt' => $toIso($r['last_active_at']),
                    'lastInvoiceAt' => $toIso($r['last_invoice_at']),
                ];
            }, $rows))),
        ]);
    }

    /**
     * @return array{emails: list<string>, system: bool}
     */
    private static function parseExcludeList(mixed $raw): array
    {
        $emails = [];
        $system = false;
        foreach (explode(',', (string) $raw) as $term) {
            $term = mb_strtolower(trim($term));
            if ($term === '') {
                continue;
            }
            if ($term === 'system') {
                $system = true;
                continue;
            }
            if (\count($emails) < 50) {
                $emails[] = $term;
            }
        }

        return ['emails' => array_values(array_unique($emails)), 'system' => $system];
    }

    #[Route('/email-logs', methods: ['GET'])]
    public function emailLogs(Request $request): JsonResponse
    {
        $page = $request->query->getInt('page', 1);
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));
        $search = $request->query->get('search');
        $category = $request->query->get('category');
        $status = $request->query->get('status');

        $result = $this->emailLogRepository->findAllPaginated($page, $limit, $search, $category, $status);

        $data = json_decode($this->serializer->serialize($result['data'], 'json', ['groups' => ['email_log:list']]), true);

        return $this->json([
            'data' => $data,
            'total' => $result['total'],
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    #[Route('/email-logs/{id}', methods: ['GET'], requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    public function emailLogDetail(string $id): JsonResponse
    {
        $emailLog = $this->emailLogRepository->find(Uuid::fromString($id));
        if (!$emailLog) {
            return $this->json(['error' => 'Email log not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($this->serializer->serialize($emailLog, 'json', ['groups' => ['email_log:detail', 'email_event:list']]), true);

        return $this->json($data);
    }

    #[Route('/users/{id}/impersonate', methods: ['POST'])]
    public function impersonate(string $id, Request $request): JsonResponse
    {
        /** @var User $admin */
        $admin = $this->getUser();

        $targetUser = $this->userRepository->find(Uuid::fromString($id));
        if (!$targetUser) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        if ($targetUser->getId()->equals($admin->getId())) {
            return $this->json(['error' => 'Cannot impersonate yourself.'], Response::HTTP_BAD_REQUEST);
        }

        if (\in_array('ROLE_SUPER_ADMIN', $targetUser->getRoles(), true)) {
            return $this->json(['error' => 'Cannot impersonate another super admin.'], Response::HTTP_FORBIDDEN);
        }

        $token = $this->jwtManager->createFromPayload($targetUser, [
            'impersonator' => (string) $admin->getId(),
        ]);

        // Audit log
        $auditLog = new AuditLog();
        $auditLog->setAction('impersonate');
        $auditLog->setEntityType('User');
        $auditLog->setEntityId((string) $targetUser->getId());
        $auditLog->setChanges([
            'adminId' => (string) $admin->getId(),
            'adminEmail' => $admin->getEmail(),
            'targetEmail' => $targetUser->getEmail(),
        ]);
        $auditLog->setUser($admin);
        $auditLog->setIpAddress($request->getClientIp());
        $auditLog->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 500));
        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();

        return $this->json([
            'token' => $token,
            'user' => $this->serializeUser($targetUser),
        ]);
    }

    #[Route('/telemetry/instances', methods: ['GET'])]
    public function telemetryInstances(Connection $connection): JsonResponse
    {
        $now = new \DateTimeImmutable();
        $since7 = $now->modify('-7 days')->format('Y-m-d H:i:s');
        $since30 = $now->modify('-30 days')->format('Y-m-d H:i:s');
        $utc = new \DateTimeZone('UTC');
        $day30 = $now->setTimezone($utc)->modify('-30 days')->format('Y-m-d');
        $day90 = $now->setTimezone($utc)->modify('-90 days')->format('Y-m-d');

        // An instance is established once it has reported on at least 3 different days in the last 90.
        $daysReported = 'SELECT COUNT(*) FROM telemetry_instance_day d WHERE d.instance_id = ti.instance_id AND d.day >= :day90';
        $established = "({$daysReported}) >= 3";
        $p90 = ['day90' => $day90];

        $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM telemetry_instance');
        $establishedCount = (int) $connection->fetchOne("SELECT COUNT(*) FROM telemetry_instance ti WHERE {$established}", $p90);
        $verified = (int) $connection->fetchOne('SELECT COUNT(*) FROM telemetry_instance WHERE verified = 1');
        $active7d = (int) $connection->fetchOne("SELECT COUNT(*) FROM telemetry_instance ti WHERE ti.last_seen_at >= :since AND {$established}", $p90 + ['since' => $since7]);
        $active30d = (int) $connection->fetchOne("SELECT COUNT(*) FROM telemetry_instance ti WHERE ti.last_seen_at >= :since AND {$established}", $p90 + ['since' => $since30]);

        $byVersion = array_map(
            fn (array $row) => ['version' => $row['version'], 'count' => (int) $row['count']],
            $connection->fetchAllAssociative("SELECT ti.version, COUNT(*) AS count FROM telemetry_instance ti WHERE ti.last_seen_at >= :since AND {$established} GROUP BY ti.version ORDER BY count DESC, ti.version DESC", $p90 + ['since' => $since30]),
        );
        $byEdition = array_map(
            fn (array $row) => ['edition' => $row['edition'], 'count' => (int) $row['count']],
            $connection->fetchAllAssociative("SELECT ti.edition, COUNT(*) AS count FROM telemetry_instance ti WHERE ti.last_seen_at >= :since AND {$established} GROUP BY ti.edition ORDER BY count DESC, ti.edition", $p90 + ['since' => $since30]),
        );

        // token_hash is never selected.
        $instances = array_map(
            fn (array $row) => [
                'instanceId' => $row['instance_id'],
                'edition' => $row['edition'],
                'version' => $row['version'],
                'phpVersion' => $row['php_version'],
                'firstSeenAt' => (new \DateTimeImmutable($row['first_seen_at']))->format(\DateTimeInterface::ATOM),
                'lastSeenAt' => (new \DateTimeImmutable($row['last_seen_at']))->format(\DateTimeInterface::ATOM),
                'counts' => $this->instanceCounts($row['counts']),
                'verified' => (bool) $row['verified'],
                'daysReported' => (int) $row['days_reported'],
                'established' => (int) $row['days_reported'] >= 3,
            ],
            $connection->fetchAllAssociative("SELECT ti.instance_id, ti.edition, ti.version, ti.php_version, ti.first_seen_at, ti.last_seen_at, ti.counts, ti.verified, ({$daysReported}) AS days_reported FROM telemetry_instance ti ORDER BY ti.last_seen_at DESC LIMIT 500", $p90),
        );

        // Event names are keys of a JSON object, so the sum is done here over the rows of the window.
        $sums = [];
        $rows = $connection->fetchFirstColumn(
            "SELECT dd.events FROM telemetry_instance_day dd JOIN telemetry_instance ti ON ti.instance_id = dd.instance_id WHERE dd.day >= :day30 AND {$established}",
            $p90 + ['day30' => $day30],
        );
        foreach ($rows as $json) {
            foreach ((array) json_decode((string) $json, true) as $event => $count) {
                $sums[(string) $event] = ($sums[(string) $event] ?? 0) + (int) $count;
            }
        }
        arsort($sums);
        $events30d = [];
        foreach (array_slice($sums, 0, 50, true) as $event => $count) {
            $events30d[] = ['event' => (string) $event, 'count' => $count];
        }

        return $this->json([
            'summary' => [
                'total' => $total,
                'established' => $establishedCount,
                'verified' => $verified,
                'new' => $total - $establishedCount,
                'active7d' => $active7d,
                'active30d' => $active30d,
                'byVersion' => $byVersion,
                'byEdition' => $byEdition,
            ],
            'instances' => $instances,
            'events30d' => $events30d,
        ]);
    }

    /** @return array{organizations: int, users: int, companies: int, invoicesThisMonth: int} */
    private function instanceCounts(string $json): array
    {
        $counts = (array) json_decode($json, true);

        return [
            'organizations' => (int) ($counts['organizations'] ?? 0),
            'users' => (int) ($counts['users'] ?? 0),
            'companies' => (int) ($counts['companies'] ?? 0),
            'invoicesThisMonth' => (int) ($counts['invoicesThisMonth'] ?? 0),
        ];
    }

    #[Route('/telemetry/stats', methods: ['GET'])]
    public function telemetryStats(Request $request, Connection $connection): JsonResponse
    {
        $dateFrom = $request->query->get('dateFrom');
        $dateTo = $request->query->get('dateTo');

        $totalEvents = (int) $connection->fetchOne('SELECT COUNT(*) FROM telemetry_event');

        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $todayEvents = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM telemetry_event WHERE created_at >= :today',
            ['today' => $today . ' 00:00:00']
        );

        $weekAgo = (new \DateTimeImmutable('-7 days'))->format('Y-m-d');
        $weekEvents = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM telemetry_event WHERE created_at >= :weekAgo',
            ['weekAgo' => $weekAgo . ' 00:00:00']
        );

        $thirtyDaysAgo = (new \DateTimeImmutable('-30 days'))->format('Y-m-d');
        $uniqueUsers = (int) $connection->fetchOne(
            'SELECT COUNT(DISTINCT user_id) FROM telemetry_event WHERE created_at >= :since',
            ['since' => $thirtyDaysAgo . ' 00:00:00']
        );

        $topEventsFrom = $dateFrom ?? $thirtyDaysAgo;
        $topEventsTo = $dateTo ?? (new \DateTimeImmutable('+1 day'))->format('Y-m-d');

        $topEvents = $connection->fetchAllAssociative(
            'SELECT event, COUNT(*) AS count FROM telemetry_event WHERE created_at >= :from AND created_at < :to GROUP BY event ORDER BY count DESC LIMIT 10',
            ['from' => $topEventsFrom . ' 00:00:00', 'to' => $topEventsTo . ' 00:00:00']
        );
        $topEvents = array_map(fn (array $row) => ['event' => $row['event'], 'count' => (int) $row['count']], $topEvents);

        $platformBreakdown = $connection->fetchAllAssociative(
            'SELECT platform, COUNT(*) AS count FROM telemetry_event WHERE created_at >= :from AND created_at < :to GROUP BY platform ORDER BY count DESC',
            ['from' => $topEventsFrom . ' 00:00:00', 'to' => $topEventsTo . ' 00:00:00']
        );
        $platformBreakdown = array_map(fn (array $row) => ['platform' => $row['platform'], 'count' => (int) $row['count']], $platformBreakdown);

        $dailyTrend = $connection->fetchAllAssociative(
            'SELECT DATE(created_at) AS date, COUNT(*) AS count FROM telemetry_event WHERE created_at >= :since GROUP BY DATE(created_at) ORDER BY date ASC',
            ['since' => $thirtyDaysAgo . ' 00:00:00']
        );
        $dailyTrend = array_map(fn (array $row) => ['date' => $row['date'], 'count' => (int) $row['count']], $dailyTrend);

        return $this->json([
            'totalEvents' => $totalEvents,
            'todayEvents' => $todayEvents,
            'weekEvents' => $weekEvents,
            'uniqueUsers' => $uniqueUsers,
            'topEvents' => $topEvents,
            'platformBreakdown' => $platformBreakdown,
            'dailyTrend' => $dailyTrend,
        ]);
    }

    #[Route('/telemetry/events', methods: ['GET'])]
    public function telemetryEvents(Request $request, Connection $connection): JsonResponse
    {
        $page = $request->query->getInt('page', 1);
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));
        $event = $request->query->get('event');
        $platform = $request->query->get('platform');

        $where = [];
        $params = [];

        if ($event) {
            $where[] = 't.event = :event';
            $params['event'] = $event;
        }
        if ($platform) {
            $where[] = 't.platform = :platform';
            $params['platform'] = $platform;
        }

        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM telemetry_event t {$whereClause}",
            $params
        );

        $offset = ($page - 1) * $limit;
        // `user` is reserved across SQL dialects, so let DBAL quote it the
        // way the active platform expects (backticks on MySQL, double quotes
        // on Postgres). Hard-coding either form 500's on the other engine.
        $userTable = $connection->getDatabasePlatform()->quoteSingleIdentifier('user');
        $rows = $connection->fetchAllAssociative(
            "SELECT t.id, t.user_id, t.company_id, t.event, t.properties, t.platform, t.app_version, t.created_at,
                    u.email AS user_email, u.first_name AS user_first_name, u.last_name AS user_last_name
             FROM telemetry_event t
             LEFT JOIN {$userTable} u ON u.id = t.user_id
             {$whereClause}
             ORDER BY t.created_at DESC
             LIMIT {$limit} OFFSET {$offset}",
            $params
        );

        $items = array_map(function (array $row): array {
            $fullName = trim(($row['user_first_name'] ?? '') . ' ' . ($row['user_last_name'] ?? ''));
            return [
                'id' => $row['id'],
                'userId' => $row['user_id'],
                'userEmail' => $row['user_email'],
                'userName' => $fullName !== '' ? $fullName : null,
                'companyId' => $row['company_id'],
                'event' => $row['event'],
                'properties' => json_decode($row['properties'], true),
                'platform' => $row['platform'],
                'appVersion' => $row['app_version'],
                'createdAt' => $row['created_at'],
            ];
        }, $rows);

        return $this->json([
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    /**
     * List the version-gate metadata for every supported platform: the
     * deployed YAML defaults, the DB override (if any), and the merged
     * effective values that drive /api/v1/version. Used by the admin
     * "version gate" page to render the kill-switch table.
     */
    #[Route('/version-overrides', methods: ['GET'])]
    public function listVersionOverrides(VersionGateService $gate, AppVersionOverrideRepository $repo): JsonResponse
    {
        $overrides = $repo->findAllIndexed();
        $platforms = ['ios', 'android', 'huawei'];

        $out = [];
        foreach ($platforms as $platform) {
            $defaults = $gate->defaultConfigFor($platform);
            if ($defaults === null) {
                continue;
            }
            $effective = $gate->effectiveConfigFor($platform);
            $override = $overrides[$platform] ?? null;

            $out[] = [
                'platform' => $platform,
                'defaults' => $defaults,
                'effective' => $effective,
                'override' => $override === null ? null : [
                    'minOverride' => $override->getMinOverride(),
                    'latestOverride' => $override->getLatestOverride(),
                    'storeUrlOverride' => $override->getStoreUrlOverride(),
                    'releaseNotesUrlOverride' => $override->getReleaseNotesUrlOverride(),
                    'messageOverride' => $override->getMessageOverride(),
                    'updatedAt' => $override->getUpdatedAt()->format('c'),
                    'updatedBy' => $override->getUpdatedBy()?->getEmail(),
                    'hasOverride' => $override->hasAnyOverride(),
                ],
            ];
        }

        return $this->json(['platforms' => $out]);
    }

    /**
     * Upsert the override row for a platform. Each field in the request
     * body is treated independently: present-and-non-null sets the
     * override, present-and-null clears it, absent leaves it as-is.
     * Audit-logged so we can reconstruct who flipped the kill switch
     * and when.
     */
    #[Route('/version-overrides/{platform}', methods: ['PUT'], requirements: ['platform' => 'ios|android|huawei'])]
    public function updateVersionOverride(
        string $platform,
        Request $request,
        AppVersionOverrideRepository $repo,
    ): JsonResponse {
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'Invalid JSON body.'], 400);
        }

        /** @var User $admin */
        $admin = $this->getUser();

        $override = $repo->findByPlatform($platform);
        if ($override === null) {
            $override = new AppVersionOverride($platform);
        }

        $previous = [
            'min' => $override->getMinOverride(),
            'latest' => $override->getLatestOverride(),
            'storeUrl' => $override->getStoreUrlOverride(),
            'releaseNotesUrl' => $override->getReleaseNotesUrlOverride(),
            'message' => $override->getMessageOverride(),
        ];

        if (array_key_exists('minOverride', $payload)) {
            $override->setMinOverride(is_string($payload['minOverride']) ? $payload['minOverride'] : null);
        }
        if (array_key_exists('latestOverride', $payload)) {
            $override->setLatestOverride(is_string($payload['latestOverride']) ? $payload['latestOverride'] : null);
        }
        if (array_key_exists('storeUrlOverride', $payload)) {
            $override->setStoreUrlOverride(is_string($payload['storeUrlOverride']) ? $payload['storeUrlOverride'] : null);
        }
        if (array_key_exists('releaseNotesUrlOverride', $payload)) {
            $override->setReleaseNotesUrlOverride(
                is_string($payload['releaseNotesUrlOverride']) ? $payload['releaseNotesUrlOverride'] : null,
            );
        }
        if (array_key_exists('messageOverride', $payload)) {
            $value = $payload['messageOverride'];
            if (!is_array($value)) {
                $value = null;
            } else {
                // Filter out non-string values; keep only locale → string pairs.
                $value = array_filter(
                    $value,
                    static fn ($v, $k) => is_string($k) && is_string($v) && $v !== '',
                    ARRAY_FILTER_USE_BOTH,
                );
                if ($value === []) {
                    $value = null;
                }
            }
            $override->setMessageOverride($value);
        }

        $override->setUpdatedBy($admin);
        $override->touch();

        $this->entityManager->persist($override);

        // Optional fan-out — admin can untick the checkbox on the version-gate
        // page to silently fix a typo or roll back without renotifying. The
        // dispatch happens after flush() below so the handler reads the
        // freshly-persisted override values.
        $shouldNotify = isset($payload['notify']) && $payload['notify'] === true;

        $auditLog = new AuditLog();
        $auditLog->setAction('update');
        $auditLog->setEntityType('AppVersionOverride');
        $auditLog->setEntityId($platform);
        $auditLog->setChanges([
            'before' => $previous,
            'after' => [
                'min' => $override->getMinOverride(),
                'latest' => $override->getLatestOverride(),
                'storeUrl' => $override->getStoreUrlOverride(),
                'releaseNotesUrl' => $override->getReleaseNotesUrlOverride(),
                'message' => $override->getMessageOverride(),
            ],
        ]);
        $auditLog->setUser($admin);
        $auditLog->setIpAddress($request->getClientIp());
        $auditLog->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 500));
        $this->entityManager->persist($auditLog);

        $this->entityManager->flush();

        if ($shouldNotify) {
            $this->messageBus->dispatch(new BroadcastVersionGateMessage(
                platform: $platform,
                triggeredByUserId: (string) $admin->getId(),
            ));
        }

        return $this->json([
            'platform' => $platform,
            'notified' => $shouldNotify,
            'override' => [
                'minOverride' => $override->getMinOverride(),
                'latestOverride' => $override->getLatestOverride(),
                'storeUrlOverride' => $override->getStoreUrlOverride(),
                'releaseNotesUrlOverride' => $override->getReleaseNotesUrlOverride(),
                'messageOverride' => $override->getMessageOverride(),
                'updatedAt' => $override->getUpdatedAt()->format('c'),
                'updatedBy' => $admin->getEmail(),
                'hasOverride' => $override->hasAnyOverride(),
            ],
        ]);
    }

    #[Route('/email-log', methods: ['GET'])]
    public function lifecycleEmailLog(Request $request): JsonResponse
    {
        $page = $request->query->getInt('page', 1);
        $limit = min($request->query->getInt('limit', 25), 100);
        $category = $request->query->get('category');
        $recipientEmail = $request->query->get('recipientEmail');
        $userId = $request->query->get('userId');
        $organizationId = $request->query->get('organizationId');
        $dateFrom = $request->query->get('dateFrom');
        $dateTo = $request->query->get('dateTo');
        $status = $request->query->get('status');

        $qb = $this->entityManager->createQueryBuilder()
            ->select('el', 'u')
            ->from(EmailLog::class, 'el')
            ->leftJoin('el.sentBy', 'u')
            ->orderBy('el.sentAt', 'DESC');

        if ($category !== null) {
            $qb->andWhere('el.category = :category')->setParameter('category', $category);
        }

        if ($recipientEmail !== null) {
            $qb->andWhere('el.toEmail LIKE :recipientEmail')->setParameter('recipientEmail', '%' . $recipientEmail . '%');
        }

        if ($userId !== null) {
            try {
                $userUuid = Uuid::fromString($userId);
                $qb->andWhere('u.id = :userId')->setParameter('userId', $userUuid);
            } catch (\Throwable) {
            }
        }

        // An email belongs to an organization through its company (document emails) or,
        // for lifecycle emails that have no company, through the member it was sent to,
        // recorded as sentBy.
        if ($organizationId !== null && $organizationId !== '') {
            if (!Uuid::isValid($organizationId)) {
                return $this->json(['error' => 'Invalid organizationId.'], Response::HTTP_BAD_REQUEST);
            }
            $qb->leftJoin('el.company', 'elc')
                ->andWhere(
                    'elc.organization = :organizationId'
                    . ' OR (el.company IS NULL AND u.id IN (SELECT IDENTITY(om.user) FROM App\Entity\OrganizationMembership om WHERE om.organization = :organizationId))'
                )
                ->setParameter('organizationId', Uuid::fromString($organizationId)->toRfc4122());
        }

        try {
            if ($dateFrom !== null) {
                $qb->andWhere('el.sentAt >= :dateFrom')->setParameter('dateFrom', new \DateTimeImmutable($dateFrom));
            }

            if ($dateTo !== null) {
                $qb->andWhere('el.sentAt <= :dateTo')->setParameter('dateTo', new \DateTimeImmutable($dateTo));
            }
        } catch (\Exception) {
            return $this->json(['error' => 'Invalid dateFrom or dateTo.'], Response::HTTP_BAD_REQUEST);
        }

        if ($status !== null) {
            $statusEnum = \App\Enum\EmailStatus::tryFrom($status);
            if ($statusEnum !== null) {
                $qb->andWhere('el.status = :status')->setParameter('status', $statusEnum);
            }
        }

        $total = (int) (clone $qb)->select('COUNT(el.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

        $logs = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $data = array_map(fn (EmailLog $log) => [
            'id' => (string) $log->getId(),
            'category' => $log->getCategory(),
            'recipientEmail' => $log->getToEmail(),
            'subject' => $log->getSubject(),
            'status' => $log->getStatus()->value,
            'templateUsed' => $log->getTemplateUsed(),
            'errorMessage' => $log->getErrorMessage(),
            'fromEmail' => $log->getFromEmail(),
            'sentBy' => $log->getSentBy() ? [
                'id' => (string) $log->getSentBy()->getId(),
                'email' => $log->getSentBy()->getEmail(),
            ] : null,
            'sentAt' => $log->getSentAt()?->format('c'),
        ], $logs);

        return $this->json([
            'data' => $data,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    private function serializeUser(User $u): array
    {
        return \App\Service\Admin\AdminUserDirectory::baseFields($u);
    }
}
