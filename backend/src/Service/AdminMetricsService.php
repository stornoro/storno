<?php

namespace App\Service;

use App\Repository\OrganizationRepository;
use Doctrine\ORM\EntityManagerInterface;

class AdminMetricsService
{
    /**
     * The early adopter coupon (StripeService::createCheckoutSession). Stripe holds the
     * coupon itself; this is the percentage it was created with.
     */
    public const EARLY_ADOPTER_DISCOUNT_PERCENT = 50;

    /** Settings key with the Stripe price interval, written by StripeService::syncSubscriptionStatus. */
    public const SETTINGS_BILLING_INTERVAL = 'billing_interval';

    /** A monthly period never ends further out than this, so a later period end means yearly. */
    private const LONGEST_MONTHLY_PERIOD_DAYS = 32;

    /** A recorded payment failure older than this no longer puts a subscription at risk. */
    private const AT_RISK_FAILURE_DAYS = 30;

    private const AT_RISK_LIMIT = 20;

    public function __construct(
        private readonly OrganizationRepository $organizationRepository,
        private readonly EntityManagerInterface $em,
        private readonly LicenseManager $licenseManager,
    ) {}

    /**
     * Monthly Recurring Revenue in bani (1/100 RON). See getRevenueSummary().
     */
    public function getMRR(): int
    {
        return $this->getRevenueSummary()['mrr'];
    }

    /**
     * Annual Recurring Revenue — MRR * 12.
     */
    public function getARR(): int
    {
        return $this->getMRR() * 12;
    }

    /**
     * Revenue figures shared by /admin/revenue and /admin/metrics.
     *
     * MRR counts only `active` subscriptions on a paid plan. A yearly subscription adds its
     * yearly list price divided by 12. The early adopter discount is not applied: the coupon
     * covers the first payment only. When the interval of an organization is not known it is counted
     * at the monthly list price and reported in mrrEstimatedCount. `trialing` subscriptions
     * are not revenue: they are counted apart, with what they would add if all converted.
     *
     * @return array{
     *     mrr: int,
     *     arr: int,
     *     currency: string,
     *     activeSubscriptions: int,
     *     mrrEstimatedCount: int,
     *     billingIntervals: array{month: int, year: int, estimated: int},
     *     discountedCount: int,
     *     earlyAdopterDiscountPercent: int,
     *     revenueByPlan: array<string, int>,
     *     trialing: int,
     *     trialPipelineMrr: int,
     *     pastDue: int,
     *     canceling: int,
     *     atRisk: list<array<string, mixed>>,
     * }
     */
    public function getRevenueSummary(): array
    {
        $now = new \DateTimeImmutable();

        $rows = $this->em->createQuery(
            "SELECT o.plan, o.subscriptionStatus, o.currentPeriodEnd, o.earlyAdopterDiscount, o.settings
             FROM App\Entity\Organization o
             WHERE o.subscriptionStatus IN ('active', 'trialing')"
        )->getArrayResult();

        $mrr = 0;
        $active = 0;
        $estimated = 0;
        $intervals = ['month' => 0, 'year' => 0, 'estimated' => 0];
        $discounted = 0;
        $byPlan = [];
        $trialing = 0;
        $trialPipeline = 0;

        foreach ($rows as $row) {
            $plan = self::normalizePlan($row['plan']);
            if ($plan === null) {
                continue;
            }

            $status = $row['subscriptionStatus'];
            $interval = self::resolveBillingInterval($row['settings'] ?? [], $row['currentPeriodEnd'], $status, $now);
            $amount = self::monthlyRevenue($plan, $interval, (bool) $row['earlyAdopterDiscount']);

            if ($status === 'trialing') {
                ++$trialing;
                $trialPipeline += $amount;
                continue;
            }

            ++$active;
            $mrr += $amount;
            $byPlan[$plan] = ($byPlan[$plan] ?? 0) + $amount;
            ++$intervals[$interval ?? 'estimated'];
            if ($interval === null) {
                ++$estimated;
            }
            if ($row['earlyAdopterDiscount']) {
                ++$discounted;
            }
        }

        $pastDue = (int) $this->em->createQuery(
            "SELECT COUNT(o.id) FROM App\Entity\Organization o WHERE o.subscriptionStatus = 'past_due'"
        )->getSingleScalarResult();

        $canceling = (int) $this->em->createQuery(
            "SELECT COUNT(o.id) FROM App\Entity\Organization o
             WHERE o.cancelAtPeriodEnd = true AND o.subscriptionStatus IS NOT NULL AND o.subscriptionStatus <> 'canceled'"
        )->getSingleScalarResult();

        return [
            'mrr' => $mrr,
            'arr' => $mrr * 12,
            'currency' => 'RON',
            'activeSubscriptions' => $active,
            'mrrEstimatedCount' => $estimated,
            'billingIntervals' => $intervals,
            'discountedCount' => $discounted,
            'earlyAdopterDiscountPercent' => self::EARLY_ADOPTER_DISCOUNT_PERCENT,
            'revenueByPlan' => $byPlan,
            'trialing' => $trialing,
            'trialPipelineMrr' => $trialPipeline,
            'pastDue' => $pastDue,
            'canceling' => $canceling,
            'atRisk' => $this->getAtRiskOrganizations($now),
        ];
    }

    /**
     * Monthly revenue of one subscription in bani: the monthly list price, or the yearly
     * list price over 12 for a yearly one. A null
     * interval (not known) is counted at the monthly price.
     */
    public static function monthlyRevenue(string $plan, ?string $interval, bool $earlyAdopterDiscount): int
    {
        $pricing = LicenseManager::getPlanPricing()[$plan] ?? null;
        if ($pricing === null) {
            return 0;
        }

        // The early adopter coupon takes 50% off the first payment only, so it does not
        // lower recurring revenue. discountedCount still says how many organizations had it.
        $amount = $interval === 'year' ? $pricing['yearlyPrice'] / 12 : $pricing['monthlyPrice'];

        return (int) round($amount);
    }

    /**
     * The billing interval of a subscription as far as the database knows it, or null.
     *
     * StripeService::syncSubscriptionStatus records the price interval in the settings. For
     * subscriptions not synced since that was added, an active one whose period ends more
     * than LONGEST_MONTHLY_PERIOD_DAYS away can only be yearly. Anything else is unknown:
     * a yearly subscription in its last month looks the same as a monthly one.
     */
    public static function resolveBillingInterval(
        array $settings,
        ?\DateTimeImmutable $currentPeriodEnd,
        ?string $status,
        \DateTimeImmutable $now,
    ): ?string {
        $stored = $settings[self::SETTINGS_BILLING_INTERVAL] ?? null;
        if ($stored === 'month' || $stored === 'year') {
            return $stored;
        }

        if ($status === 'active' && $currentPeriodEnd !== null
            && $currentPeriodEnd > $now->modify(sprintf('+%d days', self::LONGEST_MONTHLY_PERIOD_DAYS))) {
            return 'year';
        }

        return null;
    }

    /**
     * When the last payment failure was recorded (settings.dunning_failed_at, written by the
     * Stripe webhook and the dunning command), or null.
     */
    public static function dunningFailedAt(array $settings): ?\DateTimeImmutable
    {
        $failedAt = $settings['dunning_failed_at'] ?? null;
        if (!\is_string($failedAt) || $failedAt === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($failedAt);
        } catch (\Exception) {
            return null;
        }
    }

    private static function normalizePlan(?string $plan): ?string
    {
        if ($plan === 'pro') {
            $plan = LicenseManager::PLAN_PROFESSIONAL;
        }

        return \in_array($plan, LicenseManager::ALL_PLANS, true) ? $plan : null;
    }

    /**
     * Up to AT_RISK_LIMIT subscriptions that are past_due or unpaid, or still running with a
     * payment failure in the last AT_RISK_FAILURE_DAYS days. dunning_failed_at is never
     * cleared after a successful retry, so older failures are left out.
     *
     * @return list<array<string, mixed>>
     */
    private function getAtRiskOrganizations(\DateTimeImmutable $now): array
    {
        // settings is a JSON column; the LIKE only narrows the candidates, the date is checked below.
        $orgs = $this->em->createQuery(
            "SELECT o FROM App\Entity\Organization o
             WHERE o.subscriptionStatus IN ('past_due', 'unpaid')
             OR (o.stripeSubscriptionId IS NOT NULL AND o.settings LIKE :dunningKey)"
        )
            ->setParameter('dunningKey', '%"dunning_failed_at"%')
            ->getResult();

        $since = $now->modify(sprintf('-%d days', self::AT_RISK_FAILURE_DAYS));
        $result = [];
        foreach ($orgs as $org) {
            $failedAt = self::dunningFailedAt($org->getSettings());
            $status = $org->getSubscriptionStatus();
            if (!\in_array($status, ['past_due', 'unpaid'], true) && ($failedAt === null || $failedAt < $since)) {
                continue;
            }

            $result[] = [
                'id' => (string) $org->getId(),
                'name' => $org->getName(),
                'plan' => $org->getPlan(),
                'subscriptionStatus' => $status,
                'currentPeriodEnd' => $org->getCurrentPeriodEnd()?->format('c'),
                'dunningFailedAt' => $failedAt?->format('c'),
            ];
        }

        // Most recent failure first; rows without a recorded failure go last.
        usort($result, static fn (array $a, array $b) => strcmp((string) $b['dunningFailedAt'], (string) $a['dunningFailedAt']));

        return \array_slice($result, 0, self::AT_RISK_LIMIT);
    }

    /**
     * Churn rate as a percentage over the given number of trailing months.
     *
     * Churned: subscriptions canceled in the period (status canceled, updated in the period).
     * Base: paying subscriptions of organizations that existed at the start of the period,
     * plus those that churned in it. Trials are not paying subscriptions and stay out, and
     * so do subscriptions canceled before the period. The database keeps no subscription
     * start or cancel date, so both counts lean on the organization's createdAt and updatedAt.
     */
    public function getChurnRate(int $months = 1): float
    {
        $since = new \DateTimeImmutable(sprintf('-%d months', $months));

        $canceled = (int) $this->em->createQuery(
            "SELECT COUNT(o.id)
             FROM App\Entity\Organization o
             WHERE o.subscriptionStatus = 'canceled'
             AND o.updatedAt >= :since
             AND o.createdAt <= :since"
        )
            ->setParameter('since', $since)
            ->getSingleScalarResult();

        $stillPaying = (int) $this->em->createQuery(
            "SELECT COUNT(o.id)
             FROM App\Entity\Organization o
             WHERE o.subscriptionStatus IN ('active', 'past_due', 'unpaid')
             AND o.createdAt <= :since"
        )
            ->setParameter('since', $since)
            ->getSingleScalarResult();

        $activeAtStart = $stillPaying + $canceled;
        if ($activeAtStart === 0) {
            return 0.0;
        }

        return round(($canceled / $activeAtStart) * 100, 2);
    }

    /**
     * Trial-to-paid conversion rate as a percentage.
     * Formula: (orgs with expired trial that have an active subscription / orgs with any expired trial) * 100
     */
    public function getTrialConversionRate(): float
    {
        $now = new \DateTimeImmutable();

        // Orgs whose trial has ended (trial was set and has expired)
        $expiredTrials = (int) $this->em->createQuery(
            'SELECT COUNT(o.id)
             FROM App\Entity\Organization o
             WHERE o.trialEndsAt IS NOT NULL
             AND o.trialEndsAt < :now'
        )
            ->setParameter('now', $now)
            ->getSingleScalarResult();

        if ($expiredTrials === 0) {
            return 0.0;
        }

        // Of those, how many converted to a paid subscription
        $converted = (int) $this->em->createQuery(
            "SELECT COUNT(o.id)
             FROM App\Entity\Organization o
             WHERE o.trialEndsAt IS NOT NULL
             AND o.trialEndsAt < :now
             AND o.subscriptionStatus IN ('active', 'trialing')
             AND o.stripeSubscriptionId IS NOT NULL"
        )
            ->setParameter('now', $now)
            ->getSingleScalarResult();

        return round(($converted / $expiredTrials) * 100, 2);
    }

    /**
     * Count of active subscriptions grouped by plan.
     * Returns an associative array: ['starter' => 5, 'professional' => 3, ...]
     */
    public function getSubscriptionsByPlan(): array
    {
        $rows = $this->em->createQuery(
            "SELECT o.plan, COUNT(o.id) AS cnt
             FROM App\Entity\Organization o
             WHERE o.subscriptionStatus IN ('active', 'trialing')
             GROUP BY o.plan"
        )->getResult();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['plan']] = (int) $row['cnt'];
        }

        return $result;
    }

    /**
     * Count of organizations whose trial ends within the next 7 days.
     */
    public function getTrialsExpiringThisWeek(): int
    {
        $now = new \DateTimeImmutable();
        $inSevenDays = $now->modify('+7 days');

        return (int) $this->em->createQuery(
            'SELECT COUNT(o.id)
             FROM App\Entity\Organization o
             WHERE o.trialEndsAt IS NOT NULL
             AND o.trialEndsAt >= :now
             AND o.trialEndsAt <= :inSevenDays'
        )
            ->setParameter('now', $now)
            ->setParameter('inSevenDays', $inSevenDays)
            ->getSingleScalarResult();
    }

    /**
     * MRR grouped by plan, in bani, by the same rules as getRevenueSummary().
     * Returns an associative array: ['starter' => 19000, 'professional' => 11700, ...]
     */
    public function getRevenueByPlan(): array
    {
        return $this->getRevenueSummary()['revenueByPlan'];
    }

    /**
     * Total number of organizations.
     */
    public function getTotalOrganizations(): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(o.id) FROM App\Entity\Organization o'
        )->getSingleScalarResult();
    }

    /**
     * Total number of active users.
     */
    public function getTotalUsers(): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(u.id) FROM App\Entity\User u WHERE u.active = true'
        )->getSingleScalarResult();
    }

    /**
     * Total number of companies.
     */
    public function getTotalCompanies(): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(c.id) FROM App\Entity\Company c'
        )->getSingleScalarResult();
    }

    /**
     * Compile all metrics into a single response array.
     */
    public function getAllMetrics(): array
    {
        $revenue = $this->getRevenueSummary();

        return [
            'mrr' => $revenue['mrr'],
            'arr' => $revenue['arr'],
            'currency' => $revenue['currency'],
            'churnRate' => $this->getChurnRate(),
            'trialConversionRate' => $this->getTrialConversionRate(),
            'subscriptionsByPlan' => $this->getSubscriptionsByPlan(),
            'trialsExpiringThisWeek' => $this->getTrialsExpiringThisWeek(),
            'revenueByPlan' => $revenue['revenueByPlan'],
            'totalOrganizations' => $this->getTotalOrganizations(),
            'totalUsers' => $this->getTotalUsers(),
            'totalCompanies' => $this->getTotalCompanies(),
            'activeSubscriptions' => $revenue['activeSubscriptions'],
            'mrrEstimatedCount' => $revenue['mrrEstimatedCount'],
            'billingIntervals' => $revenue['billingIntervals'],
            'discountedCount' => $revenue['discountedCount'],
            'earlyAdopterDiscountPercent' => $revenue['earlyAdopterDiscountPercent'],
            'trialing' => $revenue['trialing'],
            'trialPipelineMrr' => $revenue['trialPipelineMrr'],
            'pastDue' => $revenue['pastDue'],
            'canceling' => $revenue['canceling'],
            'atRisk' => $revenue['atRisk'],
        ];
    }
}
