<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\StripeAppToken;
use App\Entity\User;
use App\Manager\InvoiceManager;
use App\Repository\ClientRepository;
use App\Repository\InvoiceRepository;
use App\Repository\VatRateRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\StripeClient;

class StripeAppInvoiceService
{
    public function __construct(
        private readonly InvoiceManager $invoiceManager,
        private readonly ClientRepository $clientRepository,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly VatRateRepository $vatRateRepository,
        private readonly EntityManagerInterface $em,
        private readonly PaymentService $paymentService,
        private readonly LoggerInterface $logger,
        private readonly string $stripeSecretKey,
    ) {}

    public function createFromStripeInvoice(StripeAppToken $token, array $stripeInvoice): Invoice
    {
        $company = $token->getCompany();
        $user = $token->getUser();

        $stripeInvoiceId = $stripeInvoice['id'] ?? null;
        $idempotencyKey = 'stripe_app_' . $stripeInvoiceId;

        // Check for existing invoice with this idempotency key
        $existing = $this->invoiceRepository->findOneBy([
            'company' => $company,
            'idempotencyKey' => $idempotencyKey,
        ]);
        if ($existing) {
            return $existing;
        }

        $taxIds = $stripeInvoice['customer_tax_ids'] ?? [];
        $address = $stripeInvoice['customer_address'] ?? [];
        // The shipping address stands in when the billing address has no country.
        if (empty($address['country']) && !empty($stripeInvoice['customer_shipping']['address']['country'])) {
            $address['country'] = $stripeInvoice['customer_shipping']['address']['country'];
        }

        // The country decides the VAT treatment and whether the invoice goes to
        // ANAF. A client already in Storno keeps the country stored on it. For a
        // new one it has to come from the Stripe customer, because a new Client
        // row cannot hold "unknown" and would be saved with the column default.
        $countryKnown = $this->findExistingClient(
            $company,
            $this->extractCif($taxIds),
            $stripeInvoice['customer_email'] ?? null,
        ) !== null || $this->countryFromStripe($taxIds, $address) !== null;

        // Resolve or create client
        $client = $this->resolveOrCreateClient(
            $company,
            $stripeInvoice['customer_name'] ?? null,
            $stripeInvoice['customer_email'] ?? null,
            $stripeInvoice['customer_phone'] ?? null,
            $taxIds,
            $address,
            $user,
        );

        [$vatRate, $vatCategoryCode] = $this->sellerVat($company);

        // Build invoice lines from Stripe invoice lines
        $lines = [];
        $stripeLines = $stripeInvoice['lines']['data'] ?? [];
        foreach ($stripeLines as $line) {
            $quantity = $line['quantity'] ?? 1;
            $unitPrice = self::unitPrice($line);

            $lines[] = [
                'description' => $line['description'] ?? 'Stripe invoice line',
                'quantity' => $quantity,
                'unitPrice' => (string) $unitPrice,
                'vatRate' => $vatRate,
                'vatCategoryCode' => $vatCategoryCode,
                'unitOfMeasure' => 'buc',
            ];
        }

        if (empty($lines)) {
            // Fallback: create single line from total
            $total = ($stripeInvoice['amount_due'] ?? $stripeInvoice['total'] ?? 0) / 100;
            $lines[] = [
                'description' => $stripeInvoice['description'] ?? 'Stripe invoice #' . ($stripeInvoice['number'] ?? $stripeInvoiceId),
                'quantity' => 1,
                'unitPrice' => (string) round($total / (1 + (float) $vatRate / 100), 2),
                'vatRate' => $vatRate,
                'vatCategoryCode' => $vatCategoryCode,
                'unitOfMeasure' => 'buc',
            ];
        }

        $invoiceData = [
            'lines' => $lines,
            'currency' => strtoupper($stripeInvoice['currency'] ?? 'RON'),
            'idempotencyKey' => $idempotencyKey,
            // Stripe payments are card-based; default 'bank_transfer' is wrong.
            'paymentMethod' => 'card',
            // Lets the backend apply EU reverse charge / OSS / export rules
            // from the resolved client's country and VAT status. Only a seller
            // registered for VAT has those regimes: one that is not registered
            // invoices every client outside the scope of VAT (category O).
            'autoApplyVatRules' => $company->isVatPayer(),
        ];

        // Map Stripe's effective_at (or created) to issueDate so the invoice
        // reflects when Stripe finalised the bill, not whatever clock the
        // backend has when it gets around to creating it.
        $issueTimestamp = $stripeInvoice['effective_at']
            ?? $stripeInvoice['status_transitions']['finalized_at']
            ?? $stripeInvoice['created']
            ?? null;
        if ($issueTimestamp) {
            $invoiceData['issueDate'] = date('Y-m-d', $issueTimestamp);
        }

        // Public-facing notes: Stripe invoice number for cross-reference, plus
        // any description the merchant set on Stripe.
        $noteParts = [];
        if (!empty($stripeInvoice['number'])) {
            $noteParts[] = 'Stripe ' . $stripeInvoice['number'];
        }
        if (!empty($stripeInvoice['description'])) {
            $noteParts[] = $stripeInvoice['description'];
        }
        if ($noteParts) {
            $invoiceData['notes'] = implode(' — ', $noteParts);
        }

        // PDF language follows the connected user's Storno locale; defaults to
        // Romanian on the backend side.
        $userLocale = $user?->getLocale();
        if (in_array($userLocale, ['ro', 'en', 'de', 'fr'], true)) {
            $invoiceData['language'] = $userLocale;
        }

        if ($client) {
            $invoiceData['clientId'] = $client->getId()->toRfc4122();
        } else {
            $invoiceData['receiverName'] = $stripeInvoice['customer_name'] ?? 'Client Stripe';
            $invoiceData['receiverCif'] = $this->extractCif($stripeInvoice['customer_tax_ids'] ?? []);
        }

        if (!empty($stripeInvoice['due_date'])) {
            $invoiceData['dueDate'] = date('Y-m-d', $stripeInvoice['due_date']);
        }

        $invoice = $this->invoiceManager->create($company, $invoiceData, $user);

        // Auto mode issues the invoice and, for a Romanian client, sends it to
        // ANAF. With no country to go on, the invoice stays a draft: issuing
        // would number it under a guessed VAT treatment.
        if ($token->isAutoMode() && (!$client || !$countryKnown)) {
            $this->logger->warning('Stripe App: client country unknown, invoice left as draft', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'stripeInvoiceId' => $stripeInvoiceId,
            ]);

            return $invoice;
        }

        if ($token->isAutoMode()) {
            try {
                $this->invoiceManager->issue($invoice, $user);
                $this->invoiceManager->submitToAnaf($invoice, $user);
            } catch (\Exception $e) {
                $this->logger->warning('Stripe App: auto-submit to ANAF failed', [
                    'invoiceId' => $invoice->getId()->toRfc4122(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $invoice;
    }

    public function createFromStripeInvoiceId(StripeAppToken $token, string $stripeInvoiceId): Invoice
    {
        $stripe = new StripeClient($this->stripeSecretKey);

        $stripeInvoice = $stripe->invoices->retrieve($stripeInvoiceId, [
            'expand' => ['lines'],
        ], [
            'stripe_account' => $token->getStripeAccountId(),
        ]);

        return $this->createFromStripeInvoice($token, $stripeInvoice->toArray());
    }

    public function recordPaymentFromStripeInvoice(StripeAppToken $token, array $stripeInvoice): void
    {
        $stripeInvoiceId = $stripeInvoice['id'] ?? null;
        $idempotencyKey = 'stripe_app_' . $stripeInvoiceId;

        $invoice = $this->invoiceRepository->findOneBy([
            'company' => $token->getCompany(),
            'idempotencyKey' => $idempotencyKey,
        ]);

        if (!$invoice) {
            $this->logger->info('Stripe App: no matching invoice for payment recording', [
                'stripeInvoiceId' => $stripeInvoiceId,
            ]);

            return;
        }

        $amountPaid = ($stripeInvoice['amount_paid'] ?? 0) / 100;

        if ($amountPaid <= 0) {
            return;
        }

        // Don't record if already fully paid
        if ((float) $invoice->getAmountPaid() >= (float) $invoice->getTotal()) {
            return;
        }

        try {
            $this->paymentService->recordPayment($invoice, [
                'amount' => (string) $amountPaid,
                'paymentMethod' => 'stripe',
                'reference' => 'stripe_invoice_' . $stripeInvoiceId,
                'paidAt' => (new \DateTimeImmutable())->format('Y-m-d'),
            ]);
        } catch (\Exception $e) {
            $this->logger->warning('Stripe App: payment recording failed', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function resolveOrCreateClient(
        Company $company,
        ?string $name,
        ?string $email,
        ?string $phone,
        array $taxIds,
        array $address,
        User $user,
    ): ?Client {
        $cif = $this->extractCif($taxIds);
        $vatCode = $this->extractVatCode($taxIds);

        $client = $this->findExistingClient($company, $cif, $email);
        if ($client) {
            return $client;
        }

        // Create new client if we have enough info
        if (!$name && !$email) {
            return null;
        }

        $client = new Client();
        $client->setCompany($company);
        $client->setName($name ?? $email);
        $client->setEmail($email);
        $client->setType($cif ? 'company' : 'individual');
        $client->setSource('stripe');

        if ($phone) {
            $client->setPhone($phone);
        }

        if ($cif) {
            $client->setCui($cif);
        }

        if ($vatCode) {
            $client->setVatCode($vatCode);
            $client->setIsVatPayer(true);
        }

        if (!empty($address['line1'])) {
            $client->setAddress($address['line1'] . (!empty($address['line2']) ? ', ' . $address['line2'] : ''));
        }
        if (!empty($address['city'])) {
            $client->setCity($address['city']);
        }
        if (!empty($address['state'])) {
            $client->setCounty($address['state']);
        }
        if (!empty($address['postal_code'])) {
            $client->setPostalCode($address['postal_code']);
        }

        $country = $this->countryFromStripe($taxIds, $address);
        if ($country) {
            $client->setCountry($country);
        }

        $this->em->persist($client);
        $this->em->flush();

        return $client;
    }

    /**
     * Match by CIF first, then by email. Name is not an identity key, distinct
     * payers can share a name.
     */
    private function findExistingClient(Company $company, ?string $cif, ?string $email): ?Client
    {
        if ($cif) {
            $client = $this->clientRepository->findOneBy(['company' => $company, 'cui' => $cif]);
            if ($client) {
                return $client;
            }
        }

        if ($email) {
            return $this->clientRepository->findOneBy(['company' => $company, 'email' => $email]);
        }

        return null;
    }

    /**
     * The customer's country: the address when it has one, otherwise the tax
     * id. Checkout often collects a VAT number without a billing country. Null
     * when Stripe gives nothing to go on.
     */
    private function countryFromStripe(array $taxIds, array $address): ?string
    {
        if (!empty($address['country'])) {
            return strtoupper($address['country']);
        }

        $vatCode = $this->extractVatCode($taxIds);
        if ($vatCode && preg_match('/^([A-Z]{2})/', $vatCode, $m)) {
            return $m[1];
        }

        return $this->extractCif($taxIds) !== null ? 'RO' : null;
    }

    /**
     * VAT rate and category for a line before the client-based rules run: the
     * company's default rate for a seller registered for VAT, outside the scope
     * of VAT for one that is not.
     *
     * @return array{0: string, 1: string}
     */
    private function sellerVat(Company $company): array
    {
        if (!$company->isVatPayer()) {
            return ['0.00', 'O'];
        }

        $default = $this->vatRateRepository->findDefaultByCompany($company);

        return $default
            ? [$default->getRate(), $default->getCategoryCode()]
            : ['21.00', 'S'];
    }

    /**
     * Price of one unit of a Stripe invoice line, in the invoice currency.
     *
     * The app posts a line with `unit_amount` already set. A webhook event carries the raw
     * Stripe line, where `amount` is the total of the line: taking it as the unit price
     * multiplied the line by its quantity once more. The per-unit price is read from where the
     * API version puts it, and otherwise worked out from the line total.
     */
    public static function unitPrice(array $line): float
    {
        $cents = $line['unit_amount']
            ?? $line['price']['unit_amount']
            ?? $line['pricing']['unit_amount_decimal']
            ?? $line['unit_amount_excluding_tax']
            ?? null;
        if ($cents !== null && is_numeric($cents)) {
            return (float) $cents / 100;
        }

        $quantity = (float) ($line['quantity'] ?? 1);
        $amount = (float) ($line['amount'] ?? 0) / 100;

        return $quantity > 0 ? round($amount / $quantity, 4) : $amount;
    }

    private function extractCif(array $taxIds): ?string
    {
        foreach ($taxIds as $taxId) {
            $type = $taxId['type'] ?? '';
            $value = $taxId['value'] ?? '';

            // Romanian VAT number: eu_vat with RO prefix, or ro_tin
            if ($type === 'eu_vat' && str_starts_with($value, 'RO')) {
                return ltrim(substr($value, 2), '0');
            }
            if ($type === 'ro_tin') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Stripe stores VAT numbers like "RO12345678" or "DE123456789" under
     * `eu_vat`. The Storno Client model keeps both `cui` (digits only) and
     * `vatCode` (full prefixed code) — the latter feeds VIES validation and
     * UBL XML generation, so it must include the country prefix.
     */
    private function extractVatCode(array $taxIds): ?string
    {
        foreach ($taxIds as $taxId) {
            $type = $taxId['type'] ?? '';
            $value = $taxId['value'] ?? '';

            if ($type === 'eu_vat' && preg_match('/^[A-Z]{2}\w+$/', $value)) {
                return $value;
            }
        }

        return null;
    }
}
