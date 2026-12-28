<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\StripeAppToken;
use App\Entity\User;
use App\Enum\DocumentStatus;
use App\Manager\InvoiceManager;
use App\Repository\ClientRepository;
use App\Repository\DocumentSeriesRepository;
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
        private readonly DocumentSeriesRepository $documentSeriesRepository,
        private readonly EntityManagerInterface $em,
        private readonly PaymentService $paymentService,
        private readonly LoggerInterface $logger,
        private readonly string $stripeSecretKey,
    ) {}

    /**
     * @param bool $fromWebhook the call comes from a Stripe event, not from the app: an
     *                          unexpected failure in Auto mode is thrown, so Stripe delivers
     *                          the event again, and a second delivery finishes what the
     *                          first one left undone
     */
    public function createFromStripeInvoice(StripeAppToken $token, array $stripeInvoice, bool $fromWebhook = false): Invoice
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
            if ($fromWebhook && $token->isAutoMode() && $existing->getDeletedAt() === null) {
                // A second delivery of the event: the first one created the invoice and
                // failed before it was issued or sent. A client the app created itself
                // says nothing about the country, so only Stripe's data counts for it.
                $existingClient = $existing->getClient();
                $countryKnown = $this->countryFromStripe(
                    $stripeInvoice['customer_tax_ids'] ?? [],
                    $this->addressOf($stripeInvoice),
                ) !== null || ($existingClient !== null && $existingClient->getSource() !== 'stripe');
                $this->finishAutoMode($existing, $user, $stripeInvoiceId, $countryKnown, true);
            }

            return $existing;
        }

        $taxIds = $stripeInvoice['customer_tax_ids'] ?? [];
        $address = $this->addressOf($stripeInvoice);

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

        // The Storno invoice has the total the customer was charged in Stripe. Each line
        // carries its Stripe amount with discounts and taxes in it, as a price that includes
        // VAT, and the VAT inside it is worked out by the rules of the seller and the client.
        $lines = [];
        foreach (self::grossLines($stripeInvoice) as $line) {
            $lines[] = [
                'description' => $line['description']
                    ?? $stripeInvoice['description']
                    ?? 'Stripe invoice #' . ($stripeInvoice['number'] ?? $stripeInvoiceId),
                'quantity' => $line['quantity'],
                'unitPrice' => $line['unitPrice'],
                'vatRate' => $vatRate,
                'vatCategoryCode' => $vatCategoryCode,
                'vatIncluded' => true,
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

        // A series chosen by a Stripe metadata value, when the merchant set that up. With no
        // match the invoice takes the default series, as before.
        $seriesId = $this->seriesFor($token, $stripeInvoice);
        if ($seriesId !== null) {
            $invoiceData['documentSeriesId'] = $seriesId;
        }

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

        if ($token->isAutoMode()) {
            $this->finishAutoMode($invoice, $user, $stripeInvoiceId, $client !== null && $countryKnown, $fromWebhook);
        }

        return $invoice;
    }

    /**
     * Auto mode issues the invoice and, for a Romanian client, sends it to ANAF. With no
     * country to go on, the invoice stays a draft: issuing would number it under a guessed
     * VAT treatment.
     *
     * A refusal by a business rule (no series, no ANAF token, a client outside Romania) is
     * logged and the invoice stays where it is, since trying again gives the same answer.
     * Any other failure is thrown again when $rethrow is set, so the caller can ask Stripe
     * to deliver the event once more.
     */
    private function finishAutoMode(Invoice $invoice, User $user, ?string $stripeInvoiceId, bool $countryKnown, bool $rethrow): void
    {
        if (!$countryKnown) {
            $this->logger->warning('Stripe App: client country unknown, invoice left as draft', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'stripeInvoiceId' => $stripeInvoiceId,
            ]);

            return;
        }

        try {
            if ($invoice->getStatus() === DocumentStatus::DRAFT) {
                $this->invoiceManager->issue($invoice, $user);
            }
            if ($invoice->getStatus() === DocumentStatus::ISSUED && !$invoice->getAnafUploadId()) {
                $this->invoiceManager->submitToAnaf($invoice, $user);
            }
        } catch (\DomainException $e) {
            $this->logger->warning('Stripe App: auto mode stopped by a business rule', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'status' => $invoice->getStatus()->value,
                'error' => $e->getMessage(),
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Stripe App: auto mode failed', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'status' => $invoice->getStatus()->value,
                'error' => $e->getMessage(),
            ]);
            if ($rethrow) {
                throw $e;
            }
        }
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

        $amountPaid = number_format(((int) ($stripeInvoice['amount_paid'] ?? 0)) / 100, 2, '.', '');
        $balance = $invoice->getBalance();

        // Nothing was charged, or the invoice is already settled (a second delivery).
        if (bccomp($amountPaid, '0', 2) <= 0 || bccomp($balance, '0', 2) <= 0) {
            return;
        }

        // An invoice edited in Storno after it was created can be smaller than the charge.
        if (bccomp($amountPaid, $balance, 2) > 0) {
            $this->logger->warning('Stripe App: paid amount above the invoice balance, recorded up to the balance', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'paid' => $amountPaid,
                'balance' => $balance,
            ]);
            $amountPaid = $balance;
        }

        $paidAt = $stripeInvoice['status_transitions']['paid_at'] ?? null;

        try {
            $this->paymentService->recordPayment($invoice, [
                'amount' => $amountPaid,
                'paymentMethod' => 'stripe',
                'reference' => 'stripe_invoice_' . $stripeInvoiceId,
                'paymentDate' => date('Y-m-d', is_numeric($paidAt) ? (int) $paidAt : time()),
            ]);
        } catch (\DomainException $e) {
            $this->logger->warning('Stripe App: payment recording failed', [
                'invoiceId' => $invoice->getId()->toRfc4122(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Billing address of the Stripe customer. The shipping address stands in when the
     * billing address has no country.
     */
    /**
     * The id of the invoice series mapped to this Stripe invoice, or null for the default.
     * A mapped series that was deleted, deactivated or belongs to another document type is
     * skipped with a warning.
     */
    private function seriesFor(StripeAppToken $token, array $stripeInvoice): ?string
    {
        $key = $token->getSeriesMetadataKey();
        $map = $token->getSeriesMap();
        if ($key === null || $key === '' || $map === []) {
            return null;
        }

        $value = self::metadataValue($stripeInvoice, $key);
        if ($value === null) {
            return null;
        }

        $seriesId = $map[mb_strtolower($value)] ?? null;
        if (!is_string($seriesId) || !\Symfony\Component\Uid\Uuid::isValid($seriesId)) {
            return null;
        }

        $series = $this->documentSeriesRepository->find(\Symfony\Component\Uid\Uuid::fromString($seriesId));
        $usable = $series !== null
            && $series->isActive()
            && $series->getType() === 'invoice'
            && $series->getCompany()?->getId()->equals($token->getCompany()->getId());
        if (!$usable) {
            $this->logger->warning('Stripe App: mapped series is not usable, default series taken', [
                'stripeInvoiceId' => $stripeInvoice['id'] ?? null,
                'seriesId' => $seriesId,
            ]);

            return null;
        }

        return $seriesId;
    }

    /**
     * The value of a metadata key on a Stripe invoice. Looked up on the lines first (Stripe
     * copies the subscription's metadata onto its lines), then on the subscription details,
     * then on the invoice. Metadata set only on the product is not part of an invoice and is
     * not read.
     */
    public static function metadataValue(array $stripeInvoice, string $key): ?string
    {
        $sources = [];
        foreach ($stripeInvoice['lines']['data'] ?? [] as $line) {
            $sources[] = $line['metadata'] ?? null;
        }
        $sources[] = $stripeInvoice['subscription_details']['metadata'] ?? null;
        $sources[] = $stripeInvoice['parent']['subscription_details']['metadata'] ?? null;
        $sources[] = $stripeInvoice['metadata'] ?? null;

        foreach ($sources as $metadata) {
            if (!is_array($metadata)) {
                continue;
            }
            $value = $metadata[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function addressOf(array $stripeInvoice): array
    {
        $address = $stripeInvoice['customer_address'] ?? [];
        if (empty($address['country']) && !empty($stripeInvoice['customer_shipping']['address']['country'])) {
            $address['country'] = $stripeInvoice['customer_shipping']['address']['country'];
        }

        return $address;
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
     * The lines of a Stripe invoice as quantity and unit price, tax and discounts included,
     * adding up to the total of the Stripe invoice.
     *
     * A Stripe line holds its amount before discounts, its discounts, and its taxes, which
     * are either inside the amount or on top of it. What the customer pays for the line is
     * amount - discounts + taxes on top. The app posts lines without discounts and taxes, so
     * whenever the lines do not add up to the invoice total they are scaled to it, and the
     * last line takes the rounding.
     *
     * A line keeps its quantity when its amount divides into whole minor units, and becomes
     * one unit otherwise: the Stripe description already names the quantity.
     *
     * @return list<array{description: ?string, quantity: string, unitPrice: string}>
     */
    public static function grossLines(array $stripeInvoice): array
    {
        // amount_due is what is left after the customer's balance, so it stands in for the
        // total only on an invoice that has no lines to add up.
        $total = $stripeInvoice['total'] ?? null;
        $total = is_numeric($total) ? (int) $total : null;

        $rows = [];
        foreach ($stripeInvoice['lines']['data'] ?? [] as $line) {
            $quantity = (int) ($line['quantity'] ?? 1);
            // A line always has its amount in Stripe. One that comes with a unit price alone
            // is worth that price times its quantity.
            $unit = $line['unit_amount'] ?? $line['price']['unit_amount'] ?? $line['pricing']['unit_amount_decimal'] ?? null;
            $gross = isset($line['amount']) && is_numeric($line['amount'])
                ? (int) $line['amount']
                : (int) round((float) ($unit ?? 0) * $quantity);
            foreach ($line['discount_amounts'] ?? [] as $discount) {
                $gross -= (int) ($discount['amount'] ?? 0);
            }
            foreach ($line['tax_amounts'] ?? $line['taxes'] ?? [] as $tax) {
                $onTop = array_key_exists('inclusive', $tax)
                    ? $tax['inclusive'] === false
                    : ($tax['tax_behavior'] ?? null) === 'exclusive';
                if ($onTop) {
                    $gross += (int) ($tax['amount'] ?? 0);
                }
            }
            $rows[] = [
                'description' => $line['description'] ?? null,
                'quantity' => $quantity,
                'gross' => $gross,
            ];
        }

        if ($rows === []) {
            $whole = $total ?? $stripeInvoice['amount_due'] ?? null;

            return is_numeric($whole)
                ? [['description' => null, 'quantity' => '1', 'unitPrice' => self::money((int) $whole)]]
                : [];
        }

        $sum = array_sum(array_column($rows, 'gross'));
        if ($total !== null && $total >= 0 && $sum > 0 && $sum !== $total) {
            $left = $total;
            $last = count($rows) - 1;
            foreach ($rows as $i => $row) {
                $share = $i === $last ? $left : (int) round($row['gross'] * $total / $sum);
                $rows[$i]['gross'] = $share;
                $left -= $share;
            }
        }

        $lines = [];
        foreach ($rows as $row) {
            $quantity = $row['quantity'];
            if ($quantity < 1 || $row['gross'] % $quantity !== 0) {
                $quantity = 1;
            }
            $lines[] = [
                'description' => $row['description'],
                'quantity' => (string) $quantity,
                'unitPrice' => self::money(intdiv($row['gross'], $quantity)),
            ];
        }

        return $lines;
    }

    /** Minor units (bani, cents) as a decimal string. */
    private static function money(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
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
