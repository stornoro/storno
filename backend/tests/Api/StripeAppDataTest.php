<?php

namespace App\Tests\Api;

use App\Entity\Invoice;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tests for StripeAppDataController endpoints:
 *   GET  /stripe-app/invoices-by-stripe/{stripeInvoiceId}
 *   GET  /stripe-app/refunds/{stripeRefundId}
 *   POST /stripe-app/refunds/{stripeRefundId}/create-credit-note
 *   GET  /stripe-app/subscriptions/{id}/invoices
 *   POST /stripe-app/subscriptions/{id}/invoices/{invoiceId}/create
 *
 * Also covers the StripeAppOAuthController dashboard normalisation:
 * sent_to_provider must be returned as sent_to_anaf in both counts and invoice rows.
 */
class StripeAppDataTest extends ApiTestCase
{
    private const STRIPE_ACCOUNT = 'acct_test_data_3K7moFIW6DSK99eF';

    private function linkAccount(string $email = 'admin@localhost.com'): array
    {
        $this->login($email);
        $companyId = $this->getFirstCompanyId();

        // Device flow
        $previous = $this->token;
        $this->token = null;
        $device = $this->apiPost('/api/v1/stripe-app/oauth/device', [
            'stripe_account_id' => self::STRIPE_ACCOUNT,
        ]);
        $this->token = $previous;
        $this->assertResponseStatusCodeSame(200);

        $this->apiPost('/api/v1/stripe-app/oauth/approve', [
            'user_code' => $device['user_code'],
            'company_id' => $companyId,
            'approve' => true,
        ]);
        $this->assertResponseStatusCodeSame(200);

        sleep(2);

        $previous = $this->token;
        $this->token = null;
        $tokens = $this->apiPost('/api/v1/stripe-app/token', [
            'grant_type' => 'device_code',
            'device_code' => $device['device_code'],
            'stripe_account_id' => self::STRIPE_ACCOUNT,
        ]);
        $this->token = $previous;

        $this->assertResponseStatusCodeSame(200);
        $this->assertArrayHasKey('access_token', $tokens);

        return $tokens;
    }

    private function appTokenGet(string $uri, array $tokens): array
    {
        $previous = $this->token;
        $this->token = null;
        $resp = $this->apiGet($uri, ['X-Stripe-App-Token' => $tokens['access_token']]);
        $this->token = $previous;

        return $resp;
    }

    private function appTokenPost(string $uri, array $body, array $tokens): array
    {
        $previous = $this->token;
        $this->token = null;
        $resp = $this->apiPost($uri, $body, ['X-Stripe-App-Token' => $tokens['access_token']]);
        $this->token = $previous;

        return $resp;
    }

    // ─── /invoices-by-stripe ─────────────────────────────────────────────────

    public function testInvoicesByStripeReturnsNullWhenNotLinked(): void
    {
        $tokens = $this->linkAccount();

        $resp = $this->appTokenGet(
            '/api/v1/stripe-app/invoices-by-stripe/in_nonexistent',
            $tokens,
        );

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($resp['invoice']);
    }

    public function testInvoicesByStripeReturnsLinkedInvoice(): void
    {
        $tokens = $this->linkAccount();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $companyId = $this->getFirstCompanyId();
        $company = $em->getReference(\App\Entity\Company::class, \Symfony\Component\Uid\Uuid::fromString($companyId));

        $stripeInvoiceId = 'in_test_' . uniqid();
        $idempotencyKey = 'stripe_app_' . $stripeInvoiceId;

        $invoice = new Invoice();
        $invoice->setCompany($company);
        $invoice->setStatus(DocumentStatus::VALIDATED);
        $invoice->setDocumentType(DocumentType::INVOICE);
        $invoice->setIdempotencyKey($idempotencyKey);
        $invoice->setReceiverName('Test Client');
        $invoice->setSenderName('Test Company');
        $invoice->setCurrency('RON');
        $invoice->setNumber('TEST-' . uniqid());
        $invoice->setIssueDate(new \DateTime());

        $em->persist($invoice);
        $em->flush();
        $invoiceId = $invoice->getId();

        try {
            $resp = $this->appTokenGet(
                '/api/v1/stripe-app/invoices-by-stripe/' . $stripeInvoiceId,
                $tokens,
            );

            $this->assertResponseStatusCodeSame(200);
            $this->assertNotNull($resp['invoice']);
            $this->assertSame('validated', $resp['invoice']['status']);
            $this->assertArrayHasKey('id', $resp['invoice']);
        } finally {
            $freshEm = self::getContainer()->get(EntityManagerInterface::class);
            $toRemove = $freshEm->find(Invoice::class, $invoiceId);
            if ($toRemove) {
                $freshEm->remove($toRemove);
                $freshEm->flush();
            }
        }
    }

    public function testInvoicesByStripeRequiresToken(): void
    {
        $this->apiGet('/api/v1/stripe-app/invoices-by-stripe/in_any');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testInvoicesByStripeDoesNotLeakOtherCompany(): void
    {
        $this->login();
        $companies = $this->apiGet('/api/v1/companies');
        $this->assertGreaterThanOrEqual(2, count($companies['data'] ?? []));

        $grantedId = $companies['data'][0]['id'];
        $otherId = $companies['data'][1]['id'];

        $tokens = $this->linkAccount();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $otherCompany = $em->getReference(\App\Entity\Company::class, \Symfony\Component\Uid\Uuid::fromString($otherId));

        $stripeInvoiceId = 'in_other_' . uniqid();
        $idempotencyKey = 'stripe_app_' . $stripeInvoiceId;

        $invoice = new Invoice();
        $invoice->setCompany($otherCompany);
        $invoice->setStatus(DocumentStatus::VALIDATED);
        $invoice->setDocumentType(DocumentType::INVOICE);
        $invoice->setIdempotencyKey($idempotencyKey);
        $invoice->setReceiverName('Other Company Client');
        $invoice->setSenderName('Other Company');
        $invoice->setCurrency('RON');
        $invoice->setNumber('TEST-OTHER-' . uniqid());
        $invoice->setIssueDate(new \DateTime());

        $em->persist($invoice);
        $em->flush();
        $invoiceId = $invoice->getId();

        try {
            $resp = $this->appTokenGet(
                '/api/v1/stripe-app/invoices-by-stripe/' . $stripeInvoiceId,
                $tokens,
            );

            $this->assertResponseStatusCodeSame(200);
            // The invoice belongs to another company: must NOT be returned
            $this->assertNull(
                $resp['invoice'],
                'Invoice from another company was returned for a different-company token',
            );
        } finally {
            $freshEm = self::getContainer()->get(EntityManagerInterface::class);
            $toRemove = $freshEm->find(Invoice::class, $invoiceId);
            if ($toRemove) {
                $freshEm->remove($toRemove);
                $freshEm->flush();
            }
        }
    }

    // ─── /refunds/{id} ───────────────────────────────────────────────────────

    public function testRefundDetailReturnsNullWhenNoCreditNote(): void
    {
        $tokens = $this->linkAccount();

        $resp = $this->appTokenGet(
            '/api/v1/stripe-app/refunds/re_nonexistent',
            $tokens,
        );

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($resp['creditNote']);
    }

    public function testRefundDetailReturnsLinkedCreditNote(): void
    {
        $tokens = $this->linkAccount();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $companyId = $this->getFirstCompanyId();
        $company = $em->getReference(\App\Entity\Company::class, \Symfony\Component\Uid\Uuid::fromString($companyId));

        $refundId = 're_test_' . uniqid();
        $idempotencyKey = 'stripe_app_refund_' . $refundId;

        $creditNote = new Invoice();
        $creditNote->setCompany($company);
        $creditNote->setStatus(DocumentStatus::DRAFT);
        $creditNote->setDocumentType(DocumentType::CREDIT_NOTE);
        $creditNote->setIdempotencyKey($idempotencyKey);
        $creditNote->setReceiverName('Client SRL');
        $creditNote->setSenderName('Test Company');
        $creditNote->setCurrency('RON');
        $creditNote->setNumber('CN-' . uniqid());
        $creditNote->setIssueDate(new \DateTime());

        $em->persist($creditNote);
        $em->flush();
        $creditNoteId = $creditNote->getId();

        try {
            $resp = $this->appTokenGet(
                '/api/v1/stripe-app/refunds/' . $refundId,
                $tokens,
            );

            $this->assertResponseStatusCodeSame(200);
            $this->assertNotNull($resp['creditNote']);
            $this->assertSame('draft', $resp['creditNote']['status']);
            $this->assertSame('credit_note', $resp['creditNote']['documentType']);
        } finally {
            $freshEm = self::getContainer()->get(EntityManagerInterface::class);
            $toRemove = $freshEm->find(Invoice::class, $creditNoteId);
            if ($toRemove) {
                $freshEm->remove($toRemove);
                $freshEm->flush();
            }
        }
    }

    public function testRefundDetailRequiresToken(): void
    {
        $this->apiGet('/api/v1/stripe-app/refunds/re_any');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testRefundDetailDoesNotLeakOtherCompany(): void
    {
        $this->login();
        $companies = $this->apiGet('/api/v1/companies');
        $this->assertGreaterThanOrEqual(2, count($companies['data'] ?? []));

        $otherId = $companies['data'][1]['id'];
        $tokens = $this->linkAccount(); // grants companies[0]

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $otherCompany = $em->getReference(\App\Entity\Company::class, \Symfony\Component\Uid\Uuid::fromString($otherId));

        $refundId = 're_other_' . uniqid();
        $creditNote = new Invoice();
        $creditNote->setCompany($otherCompany);
        $creditNote->setStatus(DocumentStatus::DRAFT);
        $creditNote->setDocumentType(DocumentType::CREDIT_NOTE);
        $creditNote->setIdempotencyKey('stripe_app_refund_' . $refundId);
        $creditNote->setReceiverName('Other Client');
        $creditNote->setSenderName('Other Company');
        $creditNote->setCurrency('RON');
        $creditNote->setNumber('CN-OTHER-' . uniqid());
        $creditNote->setIssueDate(new \DateTime());

        $em->persist($creditNote);
        $em->flush();
        $creditNoteId = $creditNote->getId();

        try {
            $resp = $this->appTokenGet(
                '/api/v1/stripe-app/refunds/' . $refundId,
                $tokens,
            );

            $this->assertResponseStatusCodeSame(200);
            $this->assertNull(
                $resp['creditNote'],
                'Credit note from another company was returned',
            );
        } finally {
            $freshEm = self::getContainer()->get(EntityManagerInterface::class);
            $toRemove = $freshEm->find(Invoice::class, $creditNoteId);
            if ($toRemove) {
                $freshEm->remove($toRemove);
                $freshEm->flush();
            }
        }
    }

    // ─── dashboard normalisation ──────────────────────────────────────────────

    public function testDashboardNormalisesSentToProvider(): void
    {
        $tokens = $this->linkAccount();

        $resp = $this->appTokenGet('/api/v1/stripe-app/dashboard', $tokens);

        $this->assertResponseStatusCodeSame(200);
        $this->assertArrayHasKey('counts', $resp);

        // The extension uses sent_to_anaf; the backend must not expose sent_to_provider.
        $this->assertArrayHasKey('sent_to_anaf', $resp['counts'], 'Dashboard counts must use sent_to_anaf key');
        $this->assertArrayNotHasKey('sent_to_provider', $resp['counts'], 'Dashboard must not expose sent_to_provider');
    }

    public function testDashboardInvoiceRowsNormaliseSentToProvider(): void
    {
        $tokens = $this->linkAccount();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $companyId = $this->getFirstCompanyId();
        $company = $em->getReference(\App\Entity\Company::class, \Symfony\Component\Uid\Uuid::fromString($companyId));

        $invoice = new Invoice();
        $invoice->setCompany($company);
        $invoice->setStatus(DocumentStatus::SENT_TO_PROVIDER);
        $invoice->setDocumentType(DocumentType::INVOICE);
        $invoice->setReceiverName('ANAF Test Client');
        $invoice->setSenderName('Test Company');
        $invoice->setCurrency('RON');
        $invoice->setNumber('ANAF-TEST-' . uniqid());
        $invoice->setIssueDate(new \DateTime());

        $em->persist($invoice);
        $em->flush();
        $invoiceId = $invoice->getId();

        try {
            $resp = $this->appTokenGet('/api/v1/stripe-app/dashboard', $tokens);
            $this->assertResponseStatusCodeSame(200);

            $rows = $resp['recentInvoices'] ?? [];
            foreach ($rows as $row) {
                $this->assertNotSame(
                    'sent_to_provider',
                    $row['status'],
                    'Dashboard invoice row must not expose sent_to_provider status',
                );
            }
        } finally {
            $freshEm = self::getContainer()->get(EntityManagerInterface::class);
            $toRemove = $freshEm->find(Invoice::class, $invoiceId);
            if ($toRemove) {
                $freshEm->remove($toRemove);
                $freshEm->flush();
            }
        }
    }

    // ─── settings connectedUser ───────────────────────────────────────────────

    public function testSettingsReturnsConnectedUser(): void
    {
        $tokens = $this->linkAccount();

        $resp = $this->appTokenGet('/api/v1/stripe-app/settings', $tokens);

        $this->assertResponseStatusCodeSame(200);
        $this->assertArrayHasKey('connectedUser', $resp);

        if ($resp['connectedUser'] !== null) {
            $this->assertArrayHasKey('email', $resp['connectedUser']);
            $this->assertArrayHasKey('name', $resp['connectedUser']);
            $this->assertArrayHasKey('connectedAt', $resp['connectedUser']);
        }
    }

    // ─── invoice creation enrichment (StripeAppInvoiceService) ────────────────

    private function getAppTokenEntity(string $accessToken): \App\Entity\StripeAppToken
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $token = $em->getRepository(\App\Entity\StripeAppToken::class)
            ->findOneBy(['accessToken' => $accessToken]);
        $this->assertNotNull($token, 'expected an active StripeAppToken for the linked account');

        return $token;
    }

    public function testCreateFromStripeInvoicePopulatesClientAddressAndVat(): void
    {
        $tokens = $this->linkAccount();
        $token = $this->getAppTokenEntity($tokens['access_token']);

        /** @var \App\Service\StripeAppInvoiceService $service */
        $service = self::getContainer()->get(\App\Service\StripeAppInvoiceService::class);

        $stripeInvoice = [
            'id' => 'in_test_' . uniqid(),
            'number' => 'STRIPE-INV-001',
            'currency' => 'eur',
            'created' => 1735689600, // 2025-01-01
            'effective_at' => 1735689600,
            'amount_due' => 11900,
            'description' => 'Annual subscription',
            'customer_name' => 'Acme GmbH',
            'customer_email' => 'billing@acme.de',
            'customer_phone' => '+49 30 1234567',
            'customer_tax_ids' => [
                ['type' => 'eu_vat', 'value' => 'DE123456789'],
            ],
            'customer_address' => [
                'line1' => 'Friedrichstr. 100',
                'line2' => 'Etage 3',
                'city' => 'Berlin',
                'state' => 'Berlin',
                'postal_code' => '10117',
                'country' => 'DE',
            ],
            'lines' => ['data' => [
                ['description' => 'Pro plan', 'unit_amount' => 9999, 'quantity' => 1],
            ]],
        ];

        $invoice = $service->createFromStripeInvoice($token, $stripeInvoice);

        // Invoice-level enrichment
        $this->assertSame('EUR', $invoice->getCurrency());
        $this->assertSame('2025-01-01', $invoice->getIssueDate()->format('Y-m-d'));
        // Public-facing notes carry the Stripe invoice number for reconciliation.
        $this->assertStringContainsString('STRIPE-INV-001', (string) $invoice->getNotes());

        // Client-level enrichment — every field the docs say should be populated
        // when present on the Stripe customer.
        $client = $invoice->getClient();
        $this->assertNotNull($client, 'invoice should be linked to a created client');
        $this->assertSame('Acme GmbH', $client->getName());
        $this->assertSame('billing@acme.de', $client->getEmail());
        $this->assertSame('+49 30 1234567', $client->getPhone());
        $this->assertStringContainsString('Friedrichstr. 100', (string) $client->getAddress());
        $this->assertSame('Berlin', $client->getCity());
        $this->assertSame('Berlin', $client->getCounty());
        $this->assertSame('10117', $client->getPostalCode());
        $this->assertSame('DE', $client->getCountry());
        $this->assertSame('DE123456789', $client->getVatCode());
        $this->assertTrue($client->isVatPayer());
    }

    public function testCreateFromStripeInvoiceFallsBackToVatPrefixForCountry(): void
    {
        $tokens = $this->linkAccount();
        $token = $this->getAppTokenEntity($tokens['access_token']);

        /** @var \App\Service\StripeAppInvoiceService $service */
        $service = self::getContainer()->get(\App\Service\StripeAppInvoiceService::class);

        // Customer with a VAT number but no billing-address country —
        // common for Checkout-created customers.
        $stripeInvoice = [
            'id' => 'in_test_' . uniqid(),
            'currency' => 'eur',
            'created' => 1735689600,
            'amount_due' => 5000,
            'customer_name' => 'BV Holland',
            'customer_email' => 'invoices@bv-holland.nl',
            'customer_tax_ids' => [
                ['type' => 'eu_vat', 'value' => 'NL000099998B57'],
            ],
            'customer_address' => [
                'line1' => 'Damrak 1',
                'city' => 'Amsterdam',
                // no country
            ],
            'lines' => ['data' => [
                ['description' => 'Service', 'unit_amount' => 5000, 'quantity' => 1],
            ]],
        ];

        $invoice = $service->createFromStripeInvoice($token, $stripeInvoice);
        $client = $invoice->getClient();

        $this->assertNotNull($client);
        $this->assertSame('NL', $client->getCountry(), 'country should fall back to the VAT prefix');
        $this->assertSame('NL000099998B57', $client->getVatCode());
    }

    // ─── VAT treatment and auto mode (StripeAppInvoiceService) ────────────────

    /**
     * Creates an invoice from a one-line Stripe payload with the seller's VAT
     * registration and the token's auto mode forced to the given values, and
     * puts both back afterwards.
     */
    private function createWithSeller(bool $vatPayer, ?string $vatCode, bool $autoMode, array $customer): Invoice
    {
        $tokens = $this->linkAccount();
        $token = $this->getAppTokenEntity($tokens['access_token']);
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $company = $token->getCompany();
        $before = [$company->isVatPayer(), $company->getVatCode(), $token->isAutoMode()];

        $company->setVatPayer($vatPayer);
        $company->setVatCode($vatCode);
        $token->setAutoMode($autoMode);
        $em->flush();

        try {
            /** @var \App\Service\StripeAppInvoiceService $service */
            $service = self::getContainer()->get(\App\Service\StripeAppInvoiceService::class);

            return $service->createFromStripeInvoice($token, $customer + [
                'id' => 'in_test_' . uniqid(),
                'currency' => 'eur',
                'created' => 1735689600,
                'amount_due' => 10000,
                'lines' => ['data' => [
                    ['description' => 'Service', 'unit_amount' => 10000, 'quantity' => 1],
                ]],
            ]);
        } finally {
            $company->setVatPayer($before[0]);
            $company->setVatCode($before[1]);
            $token->setAutoMode($before[2]);
            $em->flush();
        }
    }

    private function euCompanyCustomer(): array
    {
        $id = uniqid();

        return [
            'customer_name' => 'Acme GmbH ' . $id,
            'customer_email' => "billing-$id@acme.de",
            'customer_tax_ids' => [['type' => 'eu_vat', 'value' => 'DE123456789']],
            'customer_address' => ['country' => 'DE'],
        ];
    }

    private function usCustomer(): array
    {
        $id = uniqid();

        return [
            'customer_name' => 'Acme Inc ' . $id,
            'customer_email' => "billing-$id@acme.com",
            'customer_address' => ['country' => 'US'],
        ];
    }

    public function testSellerNotRegisteredForVatInvoicesEuClientOutsideScope(): void
    {
        $invoice = $this->createWithSeller(false, null, false, $this->euCompanyCustomer());

        $line = $invoice->getLines()->first();
        $this->assertSame('O', $line->getVatCategoryCode());
        $this->assertSame('0.00', $line->getVatRate());
        $this->assertSame('100.00', $invoice->getTotal(), 'the total must equal the Stripe amount, no VAT on top');
    }

    public function testSellerNotRegisteredForVatInvoicesUsClientOutsideScope(): void
    {
        $invoice = $this->createWithSeller(false, null, false, $this->usCustomer());

        $line = $invoice->getLines()->first();
        $this->assertSame('O', $line->getVatCategoryCode());
        $this->assertSame('0.00', $line->getVatRate());
    }

    public function testVatRegisteredSellerAppliesReverseChargeToEuCompany(): void
    {
        $invoice = $this->createWithSeller(true, 'RO12345678', false, $this->euCompanyCustomer());

        $line = $invoice->getLines()->first();
        $this->assertSame('AE', $line->getVatCategoryCode());
        $this->assertSame('0.00', $line->getVatRate());
    }

    public function testVatRegisteredSellerUsesCompanyDefaultRateForRomanianClient(): void
    {
        $id = uniqid();
        $invoice = $this->createWithSeller(true, 'RO12345678', false, [
            'customer_name' => 'Client RO ' . $id,
            'customer_email' => "client-$id@example.ro",
            'customer_address' => ['country' => 'RO'],
        ]);

        /** @var \App\Repository\VatRateRepository $rates */
        $rates = self::getContainer()->get(\App\Repository\VatRateRepository::class);
        $expected = $rates->findDefaultByCompany($invoice->getCompany())?->getRate() ?? '21.00';

        $this->assertSame($expected, $invoice->getLines()->first()->getVatRate());
        $this->assertNotSame('19.00', $invoice->getLines()->first()->getVatRate());
    }

    public function testAutoModeIssuesForeignInvoiceWithoutSendingToAnaf(): void
    {
        $invoice = $this->createWithSeller(true, 'RO12345678', true, $this->usCustomer());

        $this->assertSame(DocumentStatus::ISSUED, $invoice->getStatus());
        $this->assertNull($invoice->getAnafUploadId());
        $this->assertNull($invoice->getScheduledSendAt());
        $this->assertSame('Z', $invoice->getLines()->first()->getVatCategoryCode());
    }

    public function testAutoModeLeavesDraftWhenCustomerCountryIsUnknown(): void
    {
        $id = uniqid();
        $invoice = $this->createWithSeller(true, 'RO12345678', true, [
            'customer_name' => 'No Country ' . $id,
            'customer_email' => "nocountry-$id@example.com",
        ]);

        $this->assertSame(DocumentStatus::DRAFT, $invoice->getStatus());
    }

    public function testCountryFallsBackToShippingAddress(): void
    {
        $id = uniqid();
        $invoice = $this->createWithSeller(true, 'RO12345678', false, [
            'customer_name' => 'Shipped ' . $id,
            'customer_email' => "shipped-$id@example.fr",
            'customer_shipping' => ['address' => ['country' => 'FR']],
        ]);

        $this->assertSame('FR', $invoice->getClient()->getCountry());
    }

    // ─── series picked by a Stripe metadata value ─────────────────────────────

    private function seriesFor(\App\Entity\Company $company, string $prefix): \App\Entity\DocumentSeries
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $series = (new \App\Entity\DocumentSeries())
            ->setCompany($company)
            ->setPrefix($prefix)
            ->setType('invoice')
            ->setActive(true);
        $em->persist($series);
        $em->flush();

        return $series;
    }

    public function testMetadataValuePicksTheMappedSeries(): void
    {
        $tokens = $this->linkAccount();
        $token = $this->getAppTokenEntity($tokens['access_token']);
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $series = $this->seriesFor($token->getCompany(), 'TA' . random_int(100, 999));

        $token->setSeriesMetadataKey('app');
        $token->setSeriesMap(['alpha' => $series->getId()->toRfc4122()]);
        $em->flush();

        try {
            /** @var \App\Service\StripeAppInvoiceService $service */
            $service = self::getContainer()->get(\App\Service\StripeAppInvoiceService::class);
            $payload = fn (array $metadata) => $this->usCustomer() + [
                'id' => 'in_test_' . uniqid(),
                'currency' => 'eur',
                'created' => 1735689600,
                'total' => 10000,
                'lines' => ['data' => [
                    ['description' => 'Service', 'amount' => 10000, 'quantity' => 1, 'metadata' => $metadata],
                ]],
            ];

            $mapped = $service->createFromStripeInvoice($token, $payload(['app' => 'Alpha']));
            $this->assertTrue($series->getId()->equals($mapped->getDocumentSeries()?->getId()));

            $other = $service->createFromStripeInvoice($token, $payload(['app' => 'unmapped']));
            $this->assertFalse($series->getId()->equals($other->getDocumentSeries()?->getId()));
        } finally {
            $token->setSeriesMetadataKey(null);
            $token->setSeriesMap([]);
            $em->flush();
        }
    }

    public function testSettingsStoreTheSeriesMap(): void
    {
        $tokens = $this->linkAccount();
        $token = $this->getAppTokenEntity($tokens['access_token']);
        $series = $this->seriesFor($token->getCompany(), 'TB' . random_int(100, 999));
        $seriesId = $series->getId()->toRfc4122();

        $previous = $this->token;
        $this->token = null;
        $headers = ['X-Stripe-App-Token' => $tokens['access_token']];

        $resp = $this->apiPut('/api/v1/stripe-app/settings', [
            'seriesMetadataKey' => ' app ',
            'seriesMap' => [' Beta ' => $seriesId],
        ], $headers);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('app', $resp['seriesMetadataKey']);
        $this->assertSame(['beta' => $seriesId], $resp['seriesMap']);
        $this->assertContains($seriesId, array_column($resp['series'], 'id'));

        $this->apiPut('/api/v1/stripe-app/settings', [
            'seriesMap' => ['beta' => '01a2b8cf-0000-7000-8000-000000000001'],
        ], $headers);
        $this->assertResponseStatusCodeSame(422);

        $resp = $this->apiPut('/api/v1/stripe-app/settings', [
            'seriesMetadataKey' => '',
            'seriesMap' => [],
        ], $headers);
        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($resp['seriesMetadataKey']);
        $this->token = $previous;
    }
}
