<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\DocumentEvent;
use App\Entity\Organization;
use App\Manager\InvoiceManager;
use App\Repository\ClientRepository;
use App\Repository\CompanyRepository;
use App\Repository\DocumentSeriesRepository;
use App\Repository\VatRateRepository;
use App\Service\EuVatRateService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Generates Storno.ro invoices for subscription payments (SaaS only).
 *
 * When BILLING_COMPANY_ID is set, this service creates invoices
 * from that company (Storno.ro) to the subscribing organization.
 * When empty (self-hosted), all methods are no-ops.
 */
class BillingInvoiceService
{
    private const EU_COUNTRY_CODES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
        'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
        'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    private ?Company $billingCompany = null;
    private bool $resolved = false;

    public function __construct(
        private readonly InvoiceManager $invoiceManager,
        private readonly CompanyRepository $companyRepository,
        private readonly ClientRepository $clientRepository,
        private readonly DocumentSeriesRepository $documentSeriesRepository,
        private readonly VatRateRepository $vatRateRepository,
        private readonly EuVatRateService $euVatRateService,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly ?string $billingCompanyId,
    ) {}

    /**
     * Create an invoice for a successful subscription payment.
     *
     * @param Organization $org       The subscribing organization (buyer)
     * @param string       $planName  Plan name (pro, business)
     * @param int          $amount    Amount in smallest currency unit (e.g. bani for RON)
     * @param string       $currency  Currency code (e.g. RON)
     * @param string       $interval  Billing interval (month, year)
     * @param string       $stripeInvoiceId Stripe invoice ID for reference
     * @param array{name?: ?string, email?: ?string, address?: ?array} $stripeBuyer Buyer details Stripe holds, used when the organization has no company yet
     * @param int          $extraSeats Paid seats included in the amount, named on the line
     * @param bool         $seatsOnly  The payment covers only seats added mid-period, not the plan
     */
    public function createSubscriptionInvoice(
        Organization $org,
        string $planName,
        int $amount,
        string $currency,
        string $interval,
        string $stripeInvoiceId,
        ?string $buyerCompanyId = null,
        array $stripeBuyer = [],
        int $extraSeats = 0,
        bool $seatsOnly = false,
    ): void {
        $company = $this->getBillingCompany();
        if (!$company) {
            return; // Self-hosted or not configured — skip
        }

        // Prevent duplicate invoices for the same Stripe invoice
        $idempotencyKey = 'stripe_' . $stripeInvoiceId;

        // Resolve document series for billing (look for a series with prefix "AF" or the first active one)
        $series = $this->documentSeriesRepository->findOneBy([
            'company' => $company,
            'type' => 'invoice',
            'active' => true,
            'source' => 'billing',
        ]);
        if (!$series) {
            $series = $this->documentSeriesRepository->findOneBy([
                'company' => $company,
                'type' => 'invoice',
                'active' => true,
            ]);
        }

        $periodLabel = $interval === 'year' ? 'an' : 'luna';
        $planLabel = ucfirst($planName);
        $unitPrice = number_format($amount / 100, 2, '.', '');

        $description = sprintf('Abonament Storno.ro %s — %s', $planLabel, $periodLabel);
        if ($seatsOnly) {
            $description = sprintf('Locuri suplimentare de utilizator, abonament Storno.ro %s', $planLabel);
        } elseif ($extraSeats > 0) {
            $description .= sprintf(', cu %d %s', $extraSeats, $extraSeats === 1 ? 'loc suplimentar' : 'locuri suplimentare');
        }

        // Resolve buyer company: use the company selected at checkout, fallback to org's first company
        $buyerCompany = null;
        if ($buyerCompanyId) {
            try {
                $buyerCompany = $this->companyRepository->find(Uuid::fromString($buyerCompanyId));
            } catch (\Exception $e) {
                // Invalid UUID, ignore
            }
        }
        if (!$buyerCompany) {
            $orgCompanies = $org->getCompanies();
            $buyerCompany = $orgCompanies->count() > 0 ? $orgCompanies->first() : null;
        }
        // Find or create a Client entity in the billing company for the buyer
        $clientId = null;
        if ($buyerCompany) {
            $client = $this->findOrCreateBillingClient($company, $buyerCompany);
            $clientId = (string) $client->getId();
        } else {
            // No company yet: the buyer is a person. A Client makes the XML carry
            // the buyer party with the 13-zero CNP; a bare receiverName is rejected.
            $client = $this->findOrCreateIndividualBillingClient($company, $org, $stripeBuyer);
            $clientId = (string) $client->getId();
        }

        // Determine VAT based on buyer's country and billing company settings
        [$vatRate, $vatCategoryCode] = $this->resolveVatForBuyer($company, $org, $buyerCompany);

        $data = [
            'issueDate' => (new \DateTime())->format('Y-m-d'),
            'dueDate' => (new \DateTime())->format('Y-m-d'), // Already paid
            'currency' => strtoupper($currency),
            'clientId' => $clientId,
            'receiverName' => $clientId ? null : $org->getName(),
            'notes' => sprintf('Plata procesata prin Stripe. Referinta: %s', $stripeInvoiceId),
            'paymentTerms' => 'Platit',
            'idempotencyKey' => $idempotencyKey,
            'lines' => [
                [
                    'description' => $description,
                    'quantity' => '1.0000',
                    'unitOfMeasure' => 'buc',
                    'unitPrice' => $unitPrice,
                    'vatRate' => $vatRate,
                    'vatCategoryCode' => $vatCategoryCode,
                    'vatIncluded' => true,
                    'discount' => '0.00',
                    'discountPercent' => '0.00',
                ],
            ],
        ];

        if ($series) {
            $data['documentSeriesId'] = (string) $series->getId();
        }

        try {
            // We need a system user for the event — use the company creator
            $user = $company->getCreatedBy();
            if (!$user) {
                $this->logger->error('Billing company has no createdBy user, cannot create invoice');
                return;
            }

            $invoice = $this->invoiceManager->create($company, $data, $user);

            // Issue the invoice (assigns final number from series)
            $this->invoiceManager->issue($invoice, $user);

            // Mark as paid immediately
            $previousStatus = $invoice->getStatus();
            $invoice->setPaidAt(new \DateTimeImmutable());
            $invoice->setPaymentMethod('stripe');
            $invoice->setAmountPaid($invoice->getTotal());

            $payEvent = new DocumentEvent();
            $payEvent->setPreviousStatus($previousStatus);
            $payEvent->setNewStatus($invoice->getStatus());
            $payEvent->setMetadata([
                'action' => 'payment_recorded',
                'amount' => $invoice->getTotal(),
                'paymentMethod' => 'stripe',
                'amountPaid' => $invoice->getAmountPaid(),
                'balance' => $invoice->getBalance(),
                'auto' => true,
            ]);
            $invoice->addEvent($payEvent);

            $this->em->flush();

            $this->logger->info('Billing invoice created for subscription payment', [
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'organization' => (string) $org->getId(),
                'stripeInvoiceId' => $stripeInvoiceId,
                'amount' => $unitPrice,
                'currency' => $currency,
                'vatRate' => $vatRate,
                'vatCategoryCode' => $vatCategoryCode,
            ]);
        } catch (\Throwable $e) {
            // Log but don't fail the webhook — subscription should still activate
            $this->logger->error('Failed to create billing invoice', [
                'organization' => (string) $org->getId(),
                'stripeInvoiceId' => $stripeInvoiceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Determine VAT rate and category code for a billing invoice based on EU VAT rules.
     *
     * Decision tree:
     * 1. Buyer is in same country as billing company → standard domestic VAT
     * 2. Buyer is EU + VAT payer (B2B intra-community) → reverse charge (AE, 0%)
     * 3. Buyer is EU + not VAT payer + billing company has OSS → OSS destination country rate
     * 4. Buyer is EU + not VAT payer + no OSS → standard domestic VAT
     * 5. Buyer is non-EU → export exempt (G, 0%)
     *
     * @return array{string, string} [vatRate, vatCategoryCode]
     */
    private function resolveVatForBuyer(Company $billingCompany, Organization $org, ?Company $buyerCompany = null): array
    {
        // Billing company's default VAT rate (fallback for domestic sales)
        $defaultVat = $this->vatRateRepository->findDefaultByCompany($billingCompany);
        $domesticRate = $defaultVat ? $defaultVat->getRate() : '21.00';
        $domesticCode = $defaultVat ? $defaultVat->getCategoryCode() : 'S';

        $billingCountry = $billingCompany->getCountry() ?? 'RO';

        // Resolve buyer's country from the provided company or fallback to org's first
        $buyerCountry = null;
        $buyerIsVatPayer = false;
        if (!$buyerCompany) {
            $orgCompanies = $org->getCompanies();
            $buyerCompany = $orgCompanies->count() > 0 ? $orgCompanies->first() : null;
        }
        if ($buyerCompany) {
            $buyerCountry = $buyerCompany->getCountry();
            $buyerIsVatPayer = $buyerCompany->isVatPayer();
        }

        // No buyer country info → assume domestic
        if (!$buyerCountry) {
            return [$domesticRate, $domesticCode];
        }

        // 1. Same country as billing company → domestic VAT
        if ($buyerCountry === $billingCountry) {
            return [$domesticRate, $domesticCode];
        }

        $buyerIsEu = in_array($buyerCountry, self::EU_COUNTRY_CODES, true);

        // 5. Non-EU buyer → export exempt
        if (!$buyerIsEu) {
            return ['0.00', 'G'];
        }

        // 2. EU + VAT payer (B2B) → reverse charge
        if ($buyerIsVatPayer) {
            return ['0.00', 'AE'];
        }

        // 3. EU + not VAT payer + billing company has OSS → destination country rate
        if ($billingCompany->isOss()) {
            $standardRate = $this->euVatRateService->getStandardRate($buyerCountry);
            if ($standardRate !== null) {
                return [number_format($standardRate, 2, '.', ''), 'S'];
            }
        }

        // 4. EU + not VAT payer + no OSS → domestic VAT
        return [$domesticRate, $domesticCode];
    }

    /**
     * Find or create a Client in the billing company matching the buyer's company details.
     */
    private function findOrCreateBillingClient(Company $billingCompany, Company $buyerCompany): Client
    {
        $cui = (string) $buyerCompany->getCif();
        $country = $buyerCompany->getCountry() ?? 'RO';
        $isVatPayer = $buyerCompany->isVatPayer();

        // Look for existing client by CUI
        if ($cui) {
            $existing = $this->clientRepository->findByCui($billingCompany, $cui);
            if ($existing) {
                return $existing;
            }
        }

        $client = new Client();
        $client->setCompany($billingCompany);
        $client->setType('company');
        $client->setName($buyerCompany->getName());
        $client->setCui($cui);
        $client->setCountry($country);
        $client->setAddress($buyerCompany->getAddress());
        $client->setCity($buyerCompany->getCity());
        $client->setIsVatPayer($isVatPayer);

        $this->em->persist($client);
        $this->em->flush();

        return $client;
    }

    /**
     * Find or create a person as Client of the billing company, for a subscriber
     * organization that has no company. No CUI and no CNP are set, so the UBL
     * generator writes the 13-zero identifier. The address comes from Stripe
     * Checkout; without one e-Factura validation fails with a message naming it.
     *
     * @param array{name?: ?string, email?: ?string, address?: ?array} $stripeBuyer
     */
    private function findOrCreateIndividualBillingClient(Company $billingCompany, Organization $org, array $stripeBuyer): Client
    {
        $email = trim((string) ($stripeBuyer['email'] ?? '')) ?: null;
        $address = is_array($stripeBuyer['address'] ?? null) ? $stripeBuyer['address'] : [];

        $client = $email
            ? $this->clientRepository->findOneBy(['company' => $billingCompany, 'email' => $email, 'type' => 'individual'])
            : null;

        if (!$client) {
            $client = new Client();
            $client->setCompany($billingCompany);
            $client->setType('individual');
            $client->setSource('manual');
            $client->setName(trim((string) ($stripeBuyer['name'] ?? '')) ?: $org->getName());
            $client->setEmail($email);
            $client->setIsVatPayer(false);
            $client->setCountry(!empty($address['country']) ? strtoupper($address['country']) : 'RO');
            $this->em->persist($client);
        }

        // Fill only what is missing: never overwrite an address someone corrected by hand.
        if (!$client->getAddress() && !empty($address['line1'])) {
            $client->setAddress($address['line1'] . (!empty($address['line2']) ? ', ' . $address['line2'] : ''));
        }
        if (!$client->getCity() && !empty($address['city'])) {
            $client->setCity($address['city']);
        }
        if (!$client->getCounty() && !empty($address['state'])) {
            $client->setCounty($address['state']);
        }
        if (!$client->getPostalCode() && !empty($address['postal_code'])) {
            $client->setPostalCode($address['postal_code']);
        }

        $this->em->flush();

        return $client;
    }

    private function getBillingCompany(): ?Company
    {
        if ($this->resolved) {
            return $this->billingCompany;
        }

        $this->resolved = true;

        if (empty($this->billingCompanyId)) {
            return null;
        }

        try {
            $this->billingCompany = $this->companyRepository->find(Uuid::fromString($this->billingCompanyId));
            if (!$this->billingCompany) {
                $this->logger->warning('BILLING_COMPANY_ID is set but company not found', [
                    'billingCompanyId' => $this->billingCompanyId,
                ]);
            }
        } catch (\Exception $e) {
            $this->logger->error('Invalid BILLING_COMPANY_ID', [
                'billingCompanyId' => $this->billingCompanyId,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->billingCompany;
    }
}
