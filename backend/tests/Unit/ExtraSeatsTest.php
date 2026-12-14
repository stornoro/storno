<?php

namespace App\Tests\Unit;

use App\Entity\Organization;
use App\Repository\CompanyRepository;
use App\Repository\OrganizationMembershipRepository;
use App\Repository\OrganizationRepository;
use App\Service\LicenseManager;
use App\Service\LicenseValidationService;
use App\Service\StripeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\Subscription;

/** Paid seats: what the user limit becomes, and how the Stripe seat item is read and written. */
class ExtraSeatsTest extends TestCase
{
    private const SEAT_PRICES = [
        'starter' => ['month' => 'price_seat_starter_m', 'year' => 'price_seat_starter_y'],
        'professional' => ['month' => 'price_seat_pro_m', 'year' => ''],
    ];

    private function manager(bool $jwtLicense = false, int $activeMembers = 0): LicenseManager
    {
        $validation = $this->createMock(LicenseValidationService::class);
        $validation->method('isSelfHosted')->willReturn($jwtLicense);
        $validation->method('isJwtLicense')->willReturn($jwtLicense);
        $validation->method('validateJwtLicense')->willReturn(['plan' => 'starter']);

        $memberships = $this->createMock(OrganizationMembershipRepository::class);
        $memberships->method('count')->willReturn($activeMembers);

        return new LicenseManager($this->createMock(CompanyRepository::class), $memberships, $validation, 'sk_test_saas');
    }

    private function org(string $plan, int $extraSeats, ?string $status = 'active'): Organization
    {
        return (new Organization())
            ->setPlan($plan)
            ->setExtraSeats($extraSeats)
            ->setSubscriptionStatus($status)
            ->setStripeSubscriptionId($status === null ? null : 'sub_test');
    }

    private function stripe(): StripeService
    {
        return new StripeService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(OrganizationRepository::class),
            new NullLogger(),
            '',
            '',
            'https://app.example.test',
            '',
            self::SEAT_PRICES,
        );
    }

    /** @param list<array{string, int}> $items price id and quantity, in Stripe's order */
    private function subscription(array $items, string $status = 'active'): Subscription
    {
        return Subscription::constructFrom([
            'id' => 'sub_test',
            'status' => $status,
            'cancel_at_period_end' => false,
            'cancel_at' => null,
            'items' => [
                'object' => 'list',
                'data' => array_map(static fn (array $item, int $i) => [
                    'id' => 'si_' . $i,
                    'quantity' => $item[1],
                    'current_period_end' => 1900000000,
                    'price' => ['id' => $item[0], 'recurring' => ['interval' => 'month', 'interval_count' => 1]],
                ], $items, array_keys($items)),
            ],
        ]);
    }

    public function testPaidSeatsRaiseTheUserLimit(): void
    {
        self::assertSame(5, $this->manager()->getMaxUsers($this->org('starter', 2)));
        self::assertSame(14, $this->manager()->getMaxUsers($this->org('professional', 4)));
        self::assertSame(14, $this->manager()->getFeatures($this->org('pro', 4))['maxUsersPerOrg']);
    }

    public function testSeatsDoNotCountOutsideThePlanTheyWereBoughtFor(): void
    {
        // Subscription lapsed: the organization is back on Freemium limits.
        self::assertSame(3, $this->manager()->getMaxUsers($this->org('starter', 5, 'unpaid')));
        // Business has no user limit and sells no seats.
        self::assertSame(999999, $this->manager()->getMaxUsers($this->org('business', 5)));
        // Self-hosted: the license decides, a stray local value does not.
        self::assertSame(3, $this->manager(jwtLicense: true)->getMaxUsers($this->org('starter', 5)));
    }

    public function testSeatsAreCappedAndNeverNegative(): void
    {
        self::assertSame(0, $this->org('starter', -3)->getExtraSeats());
        self::assertSame(3 + LicenseManager::MAX_EXTRA_SEATS, $this->manager()->getMaxUsers($this->org('starter', 5000)));
    }

    public function testSeatStatusForTheBillingScreen(): void
    {
        $status = $this->manager(activeMembers: 4)->getSeatStatus($this->org('starter', 2));

        self::assertSame(
            ['supported' => true, 'included' => 3, 'extra' => 2, 'total' => 5, 'used' => 4, 'max' => 100, 'unitMonthlyPrice' => 500, 'unitYearlyPrice' => 5000, 'currency' => 'RON'],
            $status,
        );
        self::assertFalse($this->manager()->getSeatStatus($this->org('business', 0))['supported']);
        self::assertFalse($this->manager()->getSeatStatus($this->org('freemium', 0, null))['supported']);
    }

    public function testBusinessHasNoSeatTerms(): void
    {
        self::assertNull(LicenseManager::getSeatConfig('business'));
        self::assertNull(LicenseManager::getSeatConfig('freemium'));
        self::assertSame(['included' => 10, 'monthlyPrice' => 900, 'yearlyPrice' => 9000], LicenseManager::getSeatConfig('professional'));
        self::assertArrayNotHasKey('includedSeats', LicenseManager::getPlanPricing()['business']);
    }

    /** @return iterable<string, array{?string, ?string, int, int}> */
    public static function planChanges(): iterable
    {
        yield 'upgrade covers the old capacity' => ['starter', 'professional', 2, 0];
        yield 'upgrade past the new included seats' => ['starter', 'professional', 9, 2];
        yield 'downgrade keeps what was bought, no more' => ['professional', 'starter', 5, 5];
        yield 'business sells no seats' => ['professional', 'business', 5, 0];
        yield 'same plan, other interval' => ['starter', 'starter', 4, 4];
        yield 'unknown plan' => ['starter', null, 4, 0];
    }

    #[DataProvider('planChanges')]
    public function testSeatsCarriedAcrossAPlanChange(?string $from, ?string $to, int $extra, int $expected): void
    {
        self::assertSame($expected, LicenseManager::carriedExtraSeats($from, $to, $extra));
    }

    public function testSyncReadsThePlanItemWhateverTheOrder(): void
    {
        $org = $this->org('starter', 0);

        $this->stripe()->syncSubscriptionStatus($org, $this->subscription([['price_seat_starter_m', 4], ['price_plan_starter', 1]]));

        self::assertSame('price_plan_starter', $org->getStripePriceId());
        self::assertSame(4, $org->getExtraSeats());
    }

    public function testSyncClearsSeatsWhenTheItemIsGoneOrTheSubscriptionEnds(): void
    {
        $org = $this->org('starter', 4);
        $this->stripe()->syncSubscriptionStatus($org, $this->subscription([['price_plan_starter', 1]]));
        self::assertSame(0, $org->getExtraSeats());

        $org = $this->org('starter', 4);
        $this->stripe()->syncSubscriptionStatus($org, $this->subscription([['price_plan_starter', 1], ['price_seat_starter_m', 4]], 'canceled'));
        self::assertSame(0, $org->getExtraSeats());
        self::assertSame('freemium', $org->getPlan());
    }

    public function testSeatPriceLookup(): void
    {
        $stripe = $this->stripe();

        self::assertSame('price_seat_starter_y', $stripe->seatPriceFor('starter', 'year'));
        self::assertNull($stripe->seatPriceFor('professional', 'year'), 'an empty env value means not sold');
        self::assertNull($stripe->seatPriceFor('business', 'month'));
        self::assertTrue($stripe->isSeatPrice('price_seat_pro_m'));
        self::assertFalse($stripe->isSeatPrice(''));
        self::assertFalse($stripe->isSeatPrice('price_plan_starter'));
    }

    public function testSeatItemChange(): void
    {
        self::assertSame([['price' => 'p', 'quantity' => 2]], StripeService::seatItemChange(null, null, 0, 'p', 2));
        self::assertSame([], StripeService::seatItemChange(null, null, 0, 'p', 0));
        self::assertSame([['id' => 'si_1', 'price' => 'p', 'quantity' => 5]], StripeService::seatItemChange('si_1', 'p', 2, 'p', 5));
        self::assertSame([['id' => 'si_1', 'deleted' => true]], StripeService::seatItemChange('si_1', 'p', 2, 'p', 0));
        self::assertSame([], StripeService::seatItemChange('si_1', 'p', 2, 'p', 2));
        self::assertSame([['id' => 'si_1', 'price' => 'p', 'quantity' => 2]], StripeService::seatItemChange('si_1', 'old', 2, 'p', 2), 'a stale price is corrected');
    }

    public function testSeatChangeIsRefusedBeforeStripeIsCalled(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->stripe()->setExtraSeats($this->org('starter', 0), 101, 1);
    }

    public function testSeatChangeNeedsASubscription(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('active paid subscription');
        $this->stripe()->setExtraSeats($this->org('starter', 0, null), 2, 1);
    }
}
