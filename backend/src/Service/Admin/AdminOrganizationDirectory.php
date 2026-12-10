<?php

namespace App\Service\Admin;

use App\Entity\Company;
use App\Entity\LicenseKey;
use App\Entity\Organization;
use App\Entity\OrganizationMembership;
use App\Enum\OrganizationRole;
use App\Repository\OrganizationRepository;
use App\Service\AdminMetricsService;
use App\Service\LicenseManager;
use App\Service\UsageTrackingService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * The super admin organization list and detail: filters and sort, the support fields of a
 * page of organizations fetched in a few grouped queries, and the trial date the admin may set.
 */
class AdminOrganizationDirectory
{
    public const SORTS = [
        'createdAt' => 'o.createdAt',
        'name' => 'o.name',
    ];

    /**
     * Plans the admin may store. Freemium is the "no paid plan" value: the entity default and
     * what Stripe cancellation writes. 'free' (LicenseManager::PLAN_EXPIRED) is left out: only
     * the self-hosted licence sync stamps it, and on SaaS it resolves to Freemium anyway.
     */
    public const SETTABLE_PLANS = [
        LicenseManager::PLAN_FREEMIUM,
        LicenseManager::PLAN_STARTER,
        LicenseManager::PLAN_PROFESSIONAL,
        LicenseManager::PLAN_BUSINESS,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrganizationRepository $organizationRepository,
        private readonly UsageTrackingService $usageTrackingService,
        private readonly LicenseManager $licenseManager,
    ) {}

    /**
     * Builds the filtered and sorted query from the list query string.
     *
     * @throws \InvalidArgumentException with a message fit for a 400 response
     */
    public function buildQuery(InputBag $query, ?\DateTimeImmutable $now = null): QueryBuilder
    {
        $now ??= new \DateTimeImmutable();

        $sort = (string) $query->get('sort', 'createdAt');
        if (!isset(self::SORTS[$sort])) {
            throw new \InvalidArgumentException('Invalid sort. Allowed: ' . implode(', ', array_keys(self::SORTS)) . '.');
        }

        $order = strtolower((string) $query->get('order', 'desc'));
        if (!\in_array($order, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Invalid order. Allowed: asc, desc.');
        }

        $qb = $this->organizationRepository->createQueryBuilder('o')
            ->orderBy(self::SORTS[$sort], strtoupper($order))
            ->addOrderBy('o.id', strtoupper($order));

        $search = $query->get('search');
        if ($search) {
            $qb->andWhere('o.name LIKE :search OR o.slug LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        $plan = (string) $query->get('plan', '');
        if ($plan !== '') {
            $qb->andWhere('o.plan = :plan')->setParameter('plan', $plan);
        }

        // "none" lists organizations that never had a Stripe subscription.
        $status = (string) $query->get('status', '');
        if ($status === 'none') {
            $qb->andWhere('o.subscriptionStatus IS NULL');
        } elseif ($status !== '') {
            $qb->andWhere('o.subscriptionStatus = :status')->setParameter('status', $status);
        }

        $active = (string) $query->get('active', '');
        if ($active !== '') {
            if ($active !== '0' && $active !== '1') {
                throw new \InvalidArgumentException('Invalid active. Allowed: 0, 1.');
            }
            $qb->andWhere('o.isActive = :active')->setParameter('active', $active === '1');
        }

        $trial = (string) $query->get('trial', '');
        if ($trial === 'active') {
            $qb->andWhere('o.trialEndsAt > :now')->setParameter('now', $now);
        } elseif ($trial === 'expired') {
            $qb->andWhere('o.trialEndsAt <= :now')->setParameter('now', $now);
        } elseif ($trial !== '') {
            throw new \InvalidArgumentException('Invalid trial. Allowed: active, expired.');
        }

        return $qb;
    }

    /**
     * Member, company, owner, invoice usage and licence data for a page of organizations,
     * a fixed number of queries whatever the page size.
     *
     * @param list<Organization> $orgs
     *
     * @return array<string, array{memberCount: int, companyCount: int, ownerEmail: ?string, invoicesThisMonth: int, hasLicenseKey: bool}>
     */
    public function pageExtras(array $orgs): array
    {
        if ($orgs === []) {
            return [];
        }

        $ids = array_map(static fn (Organization $o) => (string) $o->getId(), $orgs);
        $extras = [];
        foreach ($ids as $id) {
            $extras[$id] = ['memberCount' => 0, 'companyCount' => 0, 'ownerEmail' => null, 'invoicesThisMonth' => 0, 'hasLicenseKey' => false];
        }

        $memberRows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(m.organization) AS orgId', 'COUNT(m.id) AS cnt')
            ->from(OrganizationMembership::class, 'm')
            ->where('m.organization IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('m.organization')
            ->getQuery()
            ->getArrayResult();
        foreach ($memberRows as $row) {
            $extras[(string) $row['orgId']]['memberCount'] = (int) $row['cnt'];
        }

        $companyRows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(c.organization) AS orgId', 'COUNT(c.id) AS cnt')
            ->from(Company::class, 'c')
            ->where('c.organization IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('c.organization')
            ->getQuery()
            ->getArrayResult();
        foreach ($companyRows as $row) {
            $extras[(string) $row['orgId']]['companyCount'] = (int) $row['cnt'];
        }

        foreach ($this->ownerEmails($ids) as $orgId => $email) {
            $extras[$orgId]['ownerEmail'] = $email;
        }

        foreach ($this->usageTrackingService->getMonthlyInvoiceCounts($orgs) as $orgId => $count) {
            $extras[$orgId]['invoicesThisMonth'] = $count;
        }

        $licenseRows = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT IDENTITY(k.organization) AS orgId')
            ->from(LicenseKey::class, 'k')
            ->where('k.organization IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();
        foreach ($licenseRows as $row) {
            $extras[(string) $row['orgId']]['hasLicenseKey'] = true;
        }

        return $extras;
    }

    /**
     * Email of the first owner who joined, per organization.
     *
     * @param list<string> $orgIds
     *
     * @return array<string, string>
     */
    public function ownerEmails(array $orgIds): array
    {
        if ($orgIds === []) {
            return [];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(m.organization) AS orgId', 'u.email')
            ->from(OrganizationMembership::class, 'm')
            ->join('m.user', 'u')
            ->where('m.organization IN (:ids)')
            ->andWhere('m.role = :owner')
            ->setParameter('ids', $orgIds)
            ->setParameter('owner', OrganizationRole::OWNER)
            ->orderBy('m.joinedAt', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $emails = [];
        foreach ($rows as $row) {
            $emails[(string) $row['orgId']] ??= $row['email'];
        }

        return $emails;
    }

    /**
     * Payment failure state recorded in the organization settings.
     *
     * @return array{failedAt: ?string, attemptsSent: int}
     */
    public static function dunningState(Organization $org): array
    {
        $settings = $org->getSettings();
        $attempts = 0;
        foreach ([1, 2, 3] as $n) {
            if (!empty($settings['dunning_attempt_' . $n . '_sent'])) {
                $attempts = $n;
            }
        }

        return [
            'failedAt' => AdminMetricsService::dunningFailedAt($settings)?->format('c'),
            'attemptsSent' => $attempts,
        ];
    }

    /**
     * Self-host licence keys of an organization, without the key itself. A key carries no
     * plan of its own: the validate endpoint answers with the organization's effective plan.
     *
     * @return list<array<string, mixed>>
     */
    public function licenseKeys(Organization $org): array
    {
        $keys = $this->entityManager->getRepository(LicenseKey::class)->findBy(['organization' => $org], ['createdAt' => 'DESC']);
        $plan = $this->licenseManager->getEffectivePlan($org);

        return array_map(static fn (LicenseKey $k) => [
            'id' => (string) $k->getId(),
            'active' => $k->isActive(),
            'plan' => $plan,
            'instanceName' => $k->getInstanceName(),
            'instanceUrl' => $k->getInstanceUrl(),
            'lastValidatedAt' => $k->getLastValidatedAt()?->format('c'),
            'activatedAt' => $k->getActivatedAt()?->format('c'),
            'createdAt' => $k->getCreatedAt()->format('c'),
        ], $keys);
    }

    /**
     * Parses the trialEndsAt the admin sends: a date (the trial runs to the end of that day)
     * or an ISO 8601 date-time, at most one year ahead.
     *
     * @throws \InvalidArgumentException with a message fit for a 400 response
     */
    public static function parseTrialEndsAt(mixed $value, ?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        $now ??= new \DateTimeImmutable();
        $invalid = 'Invalid trialEndsAt. Send a date (YYYY-MM-DD) or an ISO 8601 date-time, or null to clear.';

        if (!\is_string($value)) {
            throw new \InvalidArgumentException($invalid);
        }

        $date = null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            $date = $date && $date->format('Y-m-d') === $value ? $date->setTime(23, 59, 59) : null;
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value)) {
            try {
                $date = new \DateTimeImmutable($value);
            } catch (\Exception) {
                $date = null;
            }
        }

        if (!$date) {
            throw new \InvalidArgumentException($invalid);
        }

        if ($date > $now->modify('+1 year')) {
            throw new \InvalidArgumentException('trialEndsAt can be at most one year ahead.');
        }

        return $date;
    }
}
