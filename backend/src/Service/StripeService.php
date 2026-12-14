<?php

namespace App\Service;

use App\Entity\Organization;
use App\Repository\OrganizationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\BillingPortal\Session as PortalSession;
use Stripe\Customer;
use Stripe\Stripe;
use Stripe\Subscription;
use Stripe\Webhook;

class StripeService
{
    private const EARLY_ADOPTER_LIMIT = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrganizationRepository $organizationRepository,
        private readonly LoggerInterface $logger,
        private readonly string $stripeSecretKey,
        private readonly string $stripeWebhookSecret,
        private readonly string $frontendUrl,
        private readonly string $earlyAdopterCouponId = '',
        /** @var array<string, array{month?: ?string, year?: ?string}> Stripe price ids of one extra seat, by plan and interval. */
        private readonly array $seatPriceIds = [],
    ) {
        Stripe::setApiKey($this->stripeSecretKey);
    }

    /**
     * Create a Stripe customer from Organization billing info.
     */
    public function createCustomer(Organization $org): Customer
    {
        if ($org->getStripeCustomerId()) {
            return Customer::retrieve($org->getStripeCustomerId());
        }

        $customer = Customer::create([
            'name' => $org->getName(),
            'metadata' => [
                'organization_id' => (string) $org->getId(),
            ],
        ]);

        $org->setStripeCustomerId($customer->id);
        $this->em->flush();

        $this->logger->info('Stripe customer created', [
            'organization' => (string) $org->getId(),
            'stripe_customer' => $customer->id,
        ]);

        return $customer;
    }

    /**
     * Create a Stripe Checkout Session for subscription upgrade.
     */
    public function createCheckoutSession(Organization $org, string $priceId, ?string $companyId = null): string
    {
        $customer = $this->createCustomer($org);

        $metadata = [
            'organization_id' => (string) $org->getId(),
        ];
        if ($companyId) {
            $metadata['company_id'] = $companyId;
        }

        $params = [
            'customer' => $customer->id,
            'mode' => 'subscription',
            'line_items' => [[
                'price' => $priceId,
                'quantity' => 1,
            ]],
            'success_url' => $this->frontendUrl . '/settings/billing?session_id={CHECKOUT_SESSION_ID}&status=success',
            'cancel_url' => $this->frontendUrl . '/settings/billing?status=canceled',
            'metadata' => $metadata,
            'subscription_data' => [
                'metadata' => $metadata,
            ],
        ];

        // Without a company the invoice goes to a person, and e-Factura needs the
        // buyer's address. Checkout collects it and saves it on the customer, so
        // the paid invoice carries it in customer_address.
        if (!$companyId && $org->getCompanies()->isEmpty()) {
            $params['billing_address_collection'] = 'required';
            $params['customer_update'] = ['address' => 'auto', 'name' => 'auto'];
        }

        // Apply early adopter bonus (50% off first payment) if eligible
        if ($this->isEarlyAdopterEligible($org)) {
            $params['discounts'] = [['coupon' => $this->earlyAdopterCouponId]];
        }

        $session = CheckoutSession::create($params);

        $this->logger->info('Stripe checkout session created', [
            'organization' => (string) $org->getId(),
            'session_id' => $session->id,
            'price_id' => $priceId,
        ]);

        return $session->url;
    }

    /**
     * Create a Stripe Customer Portal session for managing subscription.
     */
    public function createBillingPortalSession(Organization $org): string
    {
        if (!$org->getStripeCustomerId()) {
            throw new \RuntimeException('Organization has no Stripe customer.');
        }

        $session = PortalSession::create([
            'customer' => $org->getStripeCustomerId(),
            'return_url' => $this->frontendUrl . '/settings/billing',
        ]);

        return $session->url;
    }

    /**
     * Change an existing subscription to a different price (upgrade/downgrade).
     * Uses proration so the customer pays/receives credit for the difference.
     */
    public function changeSubscriptionPlan(Organization $org, string $newPriceId): void
    {
        if (!$org->getStripeSubscriptionId()) {
            throw new \RuntimeException('Organization has no active subscription.');
        }

        $subscription = Subscription::retrieve($org->getStripeSubscriptionId());

        if ($subscription->status === 'canceled') {
            throw new \RuntimeException('Subscription is canceled. Please create a new subscription.');
        }

        // Get the current plan item to swap (a seat item may sit next to it)
        $currentItem = $this->planItem($subscription);
        if (!$currentItem) {
            throw new \RuntimeException('Subscription has no items.');
        }

        // Don't allow changing to the same price
        if ($currentItem->price->id === $newPriceId) {
            throw new \RuntimeException('Already subscribed to this plan.');
        }

        $items = [[
            'id' => $currentItem->id,
            'price' => $newPriceId,
        ]];

        // Stripe wants every item on the same interval, and seat prices differ per
        // plan, so the seat item moves in the same call or is dropped.
        $seatItem = $this->seatItem($subscription);
        if ($seatItem) {
            $newPrice = \Stripe\Price::retrieve($newPriceId);
            $newPlan = $this->resolvePlanFromPriceId($newPriceId);
            $keep = LicenseManager::carriedExtraSeats(
                $this->resolvePlanFromPriceId($currentItem->price->id),
                $newPlan,
                (int) $seatItem->quantity,
            );
            $newSeatPriceId = $newPlan ? $this->seatPriceFor($newPlan, $newPrice->recurring->interval ?? 'month') : null;

            $items[] = $keep > 0 && $newSeatPriceId
                ? ['id' => $seatItem->id, 'price' => $newSeatPriceId, 'quantity' => $keep]
                : ['id' => $seatItem->id, 'deleted' => true];
        }

        $updated = Subscription::update($org->getStripeSubscriptionId(), [
            'items' => $items,
            'proration_behavior' => 'create_prorations',
        ]);

        // If the subscription was set to cancel, undo that since the user is actively changing plans
        if ($org->isCancelAtPeriodEnd()) {
            Subscription::update($org->getStripeSubscriptionId(), [
                'cancel_at_period_end' => false,
            ]);
            $org->setCancelAtPeriodEnd(false);
        }

        $this->syncSubscriptionStatus($org, $updated);

        $this->logger->info('Subscription plan changed', [
            'organization' => (string) $org->getId(),
            'new_price_id' => $newPriceId,
            'new_plan' => $this->resolvePlanFromPriceId($newPriceId),
        ]);
    }

    /**
     * Set the number of paid seats on top of the plan's own user limit.
     *
     * Adding seats bills the rest of the period at once and fails without
     * changing anything if the card is declined. Removing seats leaves a credit
     * on the next invoice.
     *
     * @param int $activeMembers members that hold a seat now; the new total cannot go below it
     */
    public function setExtraSeats(Organization $org, int $extraSeats, int $activeMembers): void
    {
        if ($extraSeats < 0 || $extraSeats > LicenseManager::MAX_EXTRA_SEATS) {
            throw new \InvalidArgumentException(sprintf('extraSeats must be between 0 and %d.', LicenseManager::MAX_EXTRA_SEATS));
        }

        if (!$org->getStripeSubscriptionId()) {
            throw new \RuntimeException('Extra seats need an active paid subscription.');
        }

        $subscription = Subscription::retrieve($org->getStripeSubscriptionId());
        if (!\in_array($subscription->status, ['active', 'trialing'], true)) {
            throw new \RuntimeException('Extra seats need an active paid subscription.');
        }

        $planItem = $this->planItem($subscription);
        $plan = $planItem ? $this->resolvePlanFromPriceId($planItem->price->id) : null;
        $config = LicenseManager::getSeatConfig($plan);
        if ($config === null) {
            throw new \RuntimeException('Extra seats are not sold on this plan.');
        }

        $seatPriceId = $this->seatPriceFor($plan, $planItem->price->recurring->interval ?? 'month');
        if (!$seatPriceId) {
            throw new \RuntimeException('Extra seats are not configured on this instance.');
        }

        if ($activeMembers > $config['included'] + $extraSeats) {
            throw new \RuntimeException(sprintf(
                'You have %d active members. Deactivate members before going below that number of seats.',
                $activeMembers,
            ));
        }

        $seatItem = $this->seatItem($subscription);
        $current = $seatItem ? (int) $seatItem->quantity : 0;
        $items = self::seatItemChange($seatItem?->id, $seatItem?->price->id ?? null, $current, $seatPriceId, $extraSeats);

        if ($items === []) {
            $this->syncSubscriptionStatus($org, $subscription);

            return;
        }

        $params = ['items' => $items, 'proration_behavior' => 'create_prorations'];
        if ($extraSeats > $current) {
            $params['proration_behavior'] = 'always_invoice';
            $params['payment_behavior'] = 'error_if_incomplete';
        }

        try {
            $updated = Subscription::update($subscription->id, $params);
        } catch (\Stripe\Exception\CardException $e) {
            $this->logger->warning('Extra seats payment declined', [
                'organization' => (string) $org->getId(),
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException('The payment for the extra seats was declined. Nothing was changed.');
        }

        $this->syncSubscriptionStatus($org, $updated);

        $this->logger->info('Extra seats changed', [
            'organization' => (string) $org->getId(),
            'plan' => $plan,
            'from' => $current,
            'to' => $extraSeats,
        ]);
    }

    /**
     * The `items` change that takes the seat item from its current state to the
     * wanted quantity: add, update, delete, or nothing.
     *
     * @return list<array<string, mixed>>
     */
    public static function seatItemChange(?string $itemId, ?string $itemPriceId, int $current, string $seatPriceId, int $wanted): array
    {
        if ($itemId === null) {
            return $wanted > 0 ? [['price' => $seatPriceId, 'quantity' => $wanted]] : [];
        }

        if ($wanted === 0) {
            return [['id' => $itemId, 'deleted' => true]];
        }

        if ($wanted === $current && $itemPriceId === $seatPriceId) {
            return [];
        }

        return [['id' => $itemId, 'price' => $seatPriceId, 'quantity' => $wanted]];
    }

    /** Stripe price id of one extra seat on this plan and interval, or null when not configured. */
    public function seatPriceFor(string $plan, string $interval): ?string
    {
        $id = $this->seatPriceIds[$plan][$interval] ?? null;

        return \is_string($id) && $id !== '' ? $id : null;
    }

    public function isSeatPrice(?string $priceId): bool
    {
        if ($priceId === null || $priceId === '') {
            return false;
        }

        foreach ($this->seatPriceIds as $byInterval) {
            if (\in_array($priceId, $byInterval, true)) {
                return true;
            }
        }

        return false;
    }

    /** The item that carries the plan: the first one that is not a seat item. */
    public function planItem(Subscription $subscription): ?object
    {
        foreach ($subscription->items->data ?? [] as $item) {
            if (!$this->isSeatPrice($item->price->id ?? null)) {
                return $item;
            }
        }

        return null;
    }

    public function seatItem(Subscription $subscription): ?object
    {
        foreach ($subscription->items->data ?? [] as $item) {
            if ($this->isSeatPrice($item->price->id ?? null)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Cancel subscription at period end.
     */
    public function cancelSubscription(Organization $org): void
    {
        if (!$org->getStripeSubscriptionId()) {
            throw new \RuntimeException('Organization has no active subscription.');
        }

        $subscription = Subscription::update($org->getStripeSubscriptionId(), [
            'cancel_at_period_end' => true,
        ]);

        $org->setCancelAtPeriodEnd(true);
        $this->em->flush();

        $this->logger->info('Subscription cancel scheduled', [
            'organization' => (string) $org->getId(),
            'subscription' => $subscription->id,
        ]);
    }

    /**
     * Resume a subscription that was set to cancel at period end.
     */
    public function resumeSubscription(Organization $org): void
    {
        if (!$org->getStripeSubscriptionId()) {
            throw new \RuntimeException('Organization has no subscription.');
        }

        $subscription = Subscription::update($org->getStripeSubscriptionId(), [
            'cancel_at_period_end' => false,
        ]);

        $org->setCancelAtPeriodEnd(false);
        $this->em->flush();

        $this->logger->info('Subscription resumed', [
            'organization' => (string) $org->getId(),
            'subscription' => $subscription->id,
        ]);
    }

    /**
     * Sync local subscription status from a Stripe Subscription object.
     */
    public function syncSubscriptionStatus(Organization $org, Subscription $stripeSubscription): void
    {
        $org->setSubscriptionStatus($stripeSubscription->status);

        // With paid seats the subscription has two items, in no promised order.
        $planItem = $this->planItem($stripeSubscription);

        // Stripe has two cancellation mechanisms:
        // 1. cancel_at_period_end (boolean) — cancels when period ends
        // 2. cancel_at (timestamp) — cancels at a specific date (used by Customer Portal)
        $pendingCancel = $stripeSubscription->cancel_at_period_end || $stripeSubscription->cancel_at !== null;
        $org->setCancelAtPeriodEnd($pendingCancel);

        // Use cancel_at date if set, otherwise current_period_end
        if ($pendingCancel && $stripeSubscription->cancel_at) {
            $org->setCurrentPeriodEnd(new \DateTimeImmutable('@' . $stripeSubscription->cancel_at));
        } elseif (isset($planItem->current_period_end)) {
            $org->setCurrentPeriodEnd(
                new \DateTimeImmutable('@' . $planItem->current_period_end)
            );
        }

        // Canceled subscription → downgrade to freemium, clear Stripe fields
        if ($stripeSubscription->status === 'canceled') {
            $org->setPlan(LicenseManager::PLAN_FREEMIUM);
            $org->setStripeSubscriptionId(null);
            $org->setStripePriceId(null);
            $org->setExtraSeats(0);
            $org->setCancelAtPeriodEnd(false);

            $this->em->flush();

            $this->logger->info('Subscription canceled, downgraded to freemium', [
                'organization' => (string) $org->getId(),
            ]);

            return;
        }

        $org->setStripeSubscriptionId($stripeSubscription->id);
        $org->setStripePriceId($planItem->price->id ?? null);
        $org->setExtraSeats((int) ($this->seatItem($stripeSubscription)?->quantity ?? 0));

        // The admin revenue figures need the interval and the price id alone does not say it.
        $interval = $planItem->price->recurring->interval ?? null;
        if (\is_string($interval) && ($org->getSettings()[AdminMetricsService::SETTINGS_BILLING_INTERVAL] ?? null) !== $interval) {
            $settings = $org->getSettings();
            $settings[AdminMetricsService::SETTINGS_BILLING_INTERVAL] = $interval;
            $org->setSettings($settings);
        }

        // Clear trial when subscription is active (paid)
        if ($stripeSubscription->status === 'active' && $org->getTrialEndsAt() !== null) {
            $org->setTrialEndsAt(null);
        }

        // Map Stripe price to plan name
        $plan = $this->resolvePlanFromPriceId($planItem->price->id ?? '');
        if ($plan) {
            $org->setPlan($plan);
        }

        $this->em->flush();

        $this->logger->info('Subscription status synced', [
            'organization' => (string) $org->getId(),
            'status' => $stripeSubscription->status,
            'plan' => $plan,
            'pendingCancel' => $pendingCancel,
        ]);
    }

    /**
     * Verify and parse a webhook payload.
     *
     * @return \Stripe\Event
     */
    public function constructWebhookEvent(string $payload, string $sigHeader): \Stripe\Event
    {
        return Webhook::constructEvent($payload, $sigHeader, $this->stripeWebhookSecret);
    }

    /**
     * Check if an organization is eligible for the early adopter discount.
     */
    public function isEarlyAdopterEligible(Organization $org): bool
    {
        if (empty($this->earlyAdopterCouponId)) {
            return false;
        }

        if ($org->hasEarlyAdopterDiscount()) {
            return false;
        }

        return $this->organizationRepository->countEarlyAdopters() < self::EARLY_ADOPTER_LIMIT;
    }

    /**
     * Map a Stripe Price ID to a local plan name.
     * Price IDs are configured in Stripe Dashboard and referenced here via env/config.
     * Uses price metadata 'plan' key, falling back to product metadata.
     */
    public function resolvePlanFromPriceId(string $priceId): ?string
    {
        try {
            $price = \Stripe\Price::retrieve(['id' => $priceId, 'expand' => ['product']]);

            // Check price metadata first, then product metadata
            $plan = $price->metadata['plan'] ?? null;
            if (!$plan && $price->product) {
                $plan = $price->product->metadata['plan'] ?? null;
            }

            // Normalize legacy 'pro' → 'professional'
            if ($plan === 'pro') {
                $plan = LicenseManager::PLAN_PROFESSIONAL;
            }

            if ($plan && \in_array($plan, LicenseManager::ALL_PLANS, true)) {
                return $plan;
            }

            $this->logger->warning('Could not resolve plan from Stripe price', [
                'price_id' => $priceId,
                'metadata_plan' => $plan,
            ]);

            return null;
        } catch (\Exception $e) {
            $this->logger->error('Failed to resolve plan from price', [
                'price_id' => $priceId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
