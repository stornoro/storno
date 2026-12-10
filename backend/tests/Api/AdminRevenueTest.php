<?php

namespace App\Tests\Api;

use App\Entity\Organization;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * /admin/revenue and /admin/metrics share one MRR. The test database is shared, so the
 * assertions compare the figures before and after adding a known set of organizations.
 */
class AdminRevenueTest extends ApiTestCase
{
    private const SLUG_PREFIX = 'admin-revenue-test-';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        /** @var Connection $db */
        $db = static::getContainer()->get('doctrine')->getConnection();
        $db->executeStatement('DELETE FROM organization WHERE slug LIKE ?', [self::SLUG_PREFIX . '%']);
    }

    private function createOrg(string $key, string $plan, string $status, array $settings = [], array $extra = []): Organization
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        $org = (new Organization())
            ->setName('Revenue test org ' . $key)
            ->setSlug(self::SLUG_PREFIX . $key . '-' . bin2hex(random_bytes(3)))
            ->setPlan($plan)
            ->setSubscriptionStatus($status)
            ->setStripeSubscriptionId('sub_test_' . $key)
            ->setSettings($settings)
            ->setEarlyAdopterDiscount($extra['discount'] ?? false)
            ->setCancelAtPeriodEnd($extra['canceling'] ?? false)
            ->setCurrentPeriodEnd($extra['periodEnd'] ?? new \DateTimeImmutable('+20 days'));
        $em->persist($org);
        $em->flush();

        return $org;
    }

    public function testMrrFollowsIntervalDiscountAndStatus(): void
    {
        $this->login('superadmin@storno.ro');
        $before = $this->apiGet('/api/v1/admin/revenue');
        $this->assertResponseIsSuccessful();

        $this->createOrg('monthly', 'starter', 'active', ['billing_interval' => 'month']);
        $this->createOrg('yearly', 'business', 'active', ['billing_interval' => 'year']);
        $this->createOrg('discounted', 'starter', 'active', ['billing_interval' => 'month'], ['discount' => true]);
        $this->createOrg('unknown', 'professional', 'active', [], ['periodEnd' => new \DateTimeImmutable('+10 days')]);
        $this->createOrg('canceling', 'starter', 'active', ['billing_interval' => 'month'], ['canceling' => true]);
        $this->createOrg('trial', 'professional', 'trialing', ['billing_interval' => 'month']);
        $pastDue = $this->createOrg('pastdue', 'starter', 'past_due', [
            'billing_interval' => 'month',
            'dunning_failed_at' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:sP'),
        ]);

        $after = $this->apiGet('/api/v1/admin/revenue');
        $this->assertResponseIsSuccessful();

        // 19 + 690/12 + 19 (the discount covers the first payment only) + 39 (unknown
        // interval, monthly) + 19, in bani.
        $this->assertSame(1900 + 5750 + 1900 + 3900 + 1900, $after['mrr'] - $before['mrr']);
        $this->assertSame($after['mrr'] * 12, $after['arr']);
        $this->assertSame(5, $after['activeSubscriptions'] - $before['activeSubscriptions']);
        $this->assertSame(1, $after['mrrEstimatedCount'] - $before['mrrEstimatedCount']);
        $this->assertSame(1, $after['discountedCount'] - $before['discountedCount']);
        $this->assertSame(3, $after['billingIntervals']['month'] - $before['billingIntervals']['month']);
        $this->assertSame(1, $after['billingIntervals']['year'] - $before['billingIntervals']['year']);
        $this->assertSame(1, $after['billingIntervals']['estimated'] - $before['billingIntervals']['estimated']);

        // Trials are not revenue.
        $this->assertSame(1, $after['trialing'] - $before['trialing']);
        $this->assertSame(3900, $after['trialPipelineMrr'] - $before['trialPipelineMrr']);

        $this->assertSame(1, $after['pastDue'] - $before['pastDue']);
        $this->assertSame(1, $after['canceling'] - $before['canceling']);

        $atRisk = array_column($after['atRisk'], null, 'id');
        $this->assertArrayHasKey((string) $pastDue->getId(), $atRisk);
        $row = $atRisk[(string) $pastDue->getId()];
        $this->assertSame('past_due', $row['subscriptionStatus']);
        $this->assertSame('starter', $row['plan']);
        $this->assertNotNull($row['dunningFailedAt']);
        $this->assertArrayHasKey('currentPeriodEnd', $row);

        // Keys the current revenue page reads are still there.
        foreach (['totalOrgs', 'trialCount', 'planDistribution', 'recentSubscriptions', 'currency'] as $key) {
            $this->assertArrayHasKey($key, $after);
        }

        $metrics = $this->apiGet('/api/v1/admin/metrics');
        $this->assertResponseIsSuccessful();
        $this->assertSame($after['mrr'], $metrics['mrr']);
        $this->assertSame($after['mrrEstimatedCount'], $metrics['mrrEstimatedCount']);
        $this->assertSame($after['trialPipelineMrr'], $metrics['trialPipelineMrr']);
        $this->assertSame(array_sum($metrics['revenueByPlan']), $metrics['mrr']);
        foreach (['churnRate', 'trialConversionRate', 'subscriptionsByPlan', 'trialsExpiringThisWeek', 'totalOrganizations', 'totalUsers', 'totalCompanies'] as $key) {
            $this->assertArrayHasKey($key, $metrics);
        }
    }

    public function testRevenueIsForSuperAdminsOnly(): void
    {
        $this->login('admin@localhost.com');
        $this->apiGet('/api/v1/admin/revenue');
        $this->assertResponseStatusCodeSame(403);
    }
}
