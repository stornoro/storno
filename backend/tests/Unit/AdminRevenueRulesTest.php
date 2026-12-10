<?php

namespace App\Tests\Unit;

use App\Service\Admin\AdminOrganizationDirectory;
use App\Service\AdminMetricsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The MRR rules of the admin revenue figures and the trial date the admin may set. */
class AdminRevenueRulesTest extends TestCase
{
    public function testMonthlySubscriptionCountsTheMonthlyListPrice(): void
    {
        self::assertSame(1900, AdminMetricsService::monthlyRevenue('starter', 'month', false));
        self::assertSame(3900, AdminMetricsService::monthlyRevenue('professional', 'month', false));
    }

    public function testYearlySubscriptionCountsTheYearlyPriceOverTwelve(): void
    {
        // 690 RON a year is 57.50 RON a month, not the 69 RON monthly list price.
        self::assertSame(5750, AdminMetricsService::monthlyRevenue('business', 'year', false));
        self::assertSame(1583, AdminMetricsService::monthlyRevenue('starter', 'year', false));
    }

    public function testEarlyAdopterDiscountDoesNotLowerRecurringRevenue(): void
    {
        // The coupon covers the first payment only.
        self::assertSame(1900, AdminMetricsService::monthlyRevenue('starter', 'month', true));
        self::assertSame(5750, AdminMetricsService::monthlyRevenue('business', 'year', true));
    }

    public function testUnknownIntervalIsCountedAtTheMonthlyPrice(): void
    {
        self::assertSame(3900, AdminMetricsService::monthlyRevenue('professional', null, false));
    }

    public function testPlanWithoutPriceCountsNothing(): void
    {
        self::assertSame(0, AdminMetricsService::monthlyRevenue('freemium', 'month', false));
        self::assertSame(0, AdminMetricsService::monthlyRevenue('no-such-plan', 'month', false));
    }

    public function testStoredIntervalWins(): void
    {
        $now = new \DateTimeImmutable('2026-06-01');

        self::assertSame('month', AdminMetricsService::resolveBillingInterval(['billing_interval' => 'month'], $now->modify('+200 days'), 'active', $now));
        self::assertSame('year', AdminMetricsService::resolveBillingInterval(['billing_interval' => 'year'], $now->modify('+5 days'), 'active', $now));
    }

    public function testActivePeriodEndingFarAheadIsYearly(): void
    {
        $now = new \DateTimeImmutable('2026-06-01');

        self::assertSame('year', AdminMetricsService::resolveBillingInterval([], $now->modify('+90 days'), 'active', $now));
    }

    public function testIntervalIsUnknownWhenThePeriodEndsWithinAMonth(): void
    {
        $now = new \DateTimeImmutable('2026-06-01');

        self::assertNull(AdminMetricsService::resolveBillingInterval([], $now->modify('+20 days'), 'active', $now));
        self::assertNull(AdminMetricsService::resolveBillingInterval([], null, 'active', $now));
        self::assertNull(AdminMetricsService::resolveBillingInterval(['billing_interval' => 'week'], null, 'active', $now));
    }

    public function testTrialPeriodEndDoesNotMeanYearly(): void
    {
        $now = new \DateTimeImmutable('2026-06-01');

        self::assertNull(AdminMetricsService::resolveBillingInterval([], $now->modify('+60 days'), 'trialing', $now));
    }

    public function testDunningFailedAtIsReadFromSettings(): void
    {
        self::assertSame('2026-05-01', AdminMetricsService::dunningFailedAt(['dunning_failed_at' => '2026-05-01T10:00:00+00:00'])?->format('Y-m-d'));
        self::assertNull(AdminMetricsService::dunningFailedAt([]));
        self::assertNull(AdminMetricsService::dunningFailedAt(['dunning_failed_at' => 'not a date']));
    }

    public function testTrialEndsAtAcceptsADateAndRunsToTheEndOfThatDay(): void
    {
        $now = new \DateTimeImmutable('2026-06-01T12:00:00+00:00');

        $date = AdminOrganizationDirectory::parseTrialEndsAt('2026-07-15', $now);
        self::assertSame('2026-07-15 23:59:59', $date->format('Y-m-d H:i:s'));
    }

    public function testTrialEndsAtAcceptsAnIsoDateTime(): void
    {
        $now = new \DateTimeImmutable('2026-06-01T12:00:00+00:00');

        self::assertSame('2026-07-15T08:30:00+00:00', AdminOrganizationDirectory::parseTrialEndsAt('2026-07-15T08:30:00.000Z', $now)->format('c'));
        self::assertSame('2026-07-15T08:30:00+03:00', AdminOrganizationDirectory::parseTrialEndsAt('2026-07-15T08:30:00+03:00', $now)->format('c'));
    }

    public function testTrialEndsAtMoreThanAYearAheadIsRefused(): void
    {
        $now = new \DateTimeImmutable('2026-06-01T12:00:00+00:00');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('at most one year ahead');
        AdminOrganizationDirectory::parseTrialEndsAt('2027-06-02', $now);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidTrialDates(): iterable
    {
        yield 'words' => ['next week'];
        yield 'impossible date' => ['2026-02-30'];
        yield 'number' => [1234567890];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidTrialDates')]
    public function testTrialEndsAtRejectsWhatIsNotADate(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AdminOrganizationDirectory::parseTrialEndsAt($value, new \DateTimeImmutable('2026-06-01'));
    }
}
