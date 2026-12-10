<?php

namespace App\Tests\Unit;

use App\Entity\Organization;
use App\Repository\OrganizationRepository;
use App\Service\StripeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\Subscription;

/** syncSubscriptionStatus keeps the price interval, which the admin MRR needs. */
class StripeBillingIntervalSyncTest extends TestCase
{
    private function service(): StripeService
    {
        // No API key: the plan lookup by price fails offline and the plan is left as it is.
        return new StripeService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(OrganizationRepository::class),
            new NullLogger(),
            '',
            '',
            'https://app.example.test',
        );
    }

    private function subscription(string $status, string $interval): Subscription
    {
        return Subscription::constructFrom([
            'id' => 'sub_test_interval',
            'status' => $status,
            'cancel_at_period_end' => false,
            'cancel_at' => null,
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_test',
                    'current_period_end' => (new \DateTimeImmutable('+1 year'))->getTimestamp(),
                    'price' => ['id' => 'price_test_yearly', 'recurring' => ['interval' => $interval, 'interval_count' => 1]],
                ]],
            ],
        ]);
    }

    public function testIntervalIsStoredNextToTheOtherSettings(): void
    {
        $org = (new Organization())->setPlan('business')->setSettings(['dunning_attempt_1_sent' => true]);

        $this->service()->syncSubscriptionStatus($org, $this->subscription('active', 'year'));

        self::assertSame(['dunning_attempt_1_sent' => true, 'billing_interval' => 'year'], $org->getSettings());
        self::assertSame('price_test_yearly', $org->getStripePriceId());
        self::assertSame('business', $org->getPlan());
    }

    public function testCanceledSubscriptionDoesNotStoreAnInterval(): void
    {
        $org = (new Organization())->setPlan('business');

        $this->service()->syncSubscriptionStatus($org, $this->subscription('canceled', 'month'));

        self::assertSame([], $org->getSettings());
        self::assertSame('freemium', $org->getPlan());
    }
}
