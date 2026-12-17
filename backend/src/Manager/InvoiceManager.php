<?php

namespace App\Manager;

use App\Entity\Company;
use App\Entity\DocumentEvent;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Organization;
use App\Entity\Product;
use App\Entity\User;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\EInvoiceProvider;
use App\Enum\InvoiceDirection;
use App\Enum\InvoiceTypeCode;
use App\Manager\Trait\DocumentCalculationTrait;
use App\Message\EInvoice\SubmitEInvoiceMessage;
use App\Repository\ClientRepository;
use App\Repository\DocumentSeriesRepository;
use App\Repository\InvoiceRepository;
use App\Repository\ProductRepository;
use App\Repository\StripeConnectAccountRepository;
use App\Service\Anaf\AnafTokenResolver;
use App\Service\EuVatRateService;
use App\Service\ExchangeRateService;
use App\Service\LicenseManager;
use App\Service\ReverseChargeHelper;
use App\Validator\UblExtensionsValidator;
use App\Service\Product\ProductLine;
use App\Service\Product\ProductMatcherInterface;
use App\Service\Product\SupplierProductMatcher;
use App\Event\Invoice\InvoiceCreatedEvent;
use App\Event\Invoice\InvoiceIssuedEvent;
use App\Event\Invoice\InvoiceSentToProviderEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class InvoiceManager
{
    use DocumentCalculationTrait;

    private const EU_COUNTRY_CODES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
        'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
        'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    public function __construct(
        private readonly InvoiceRepository $invoiceRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentSeriesRepository $documentSeriesRepository,
        private readonly ClientRepository $clientRepository,
        private readonly ProductRepository $productRepository,
        private readonly StripeConnectAccountRepository $connectAccountRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly AnafTokenResolver $anafTokenResolver,
        private readonly EuVatRateService $euVatRateService,
        private readonly UblExtensionsValidator $ublExtensionsValidator,
        private readonly SupplierProductMatcher $supplierProductMatcher,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LicenseManager $licenseManager,
        private readonly ProductMatcherInterface $productMatcher,
        private readonly ExchangeRateService $exchangeRateService,
    ) {}

    public function find(string $uuid): ?Invoice
    {
        return $this->invoiceRepository->find(Uuid::fromString($uuid));
    }

    public function listByCompany(Company $company, array $filters = [], int $page = 1, int $limit = 20): array
    {
        return $this->invoiceRepository->findByCompanyPaginated($company, $filters, $page, $limit);
    }

    public function create(Company $company, array $data, User $user): Invoice
    {
        // Dedup #1 — explicit idempotency key (preferred path for API clients).
        // The key is scoped to the company: the same key sent for another company is a
        // different invoice, never a replay of this one.
        if (!empty($data['idempotencyKey'])) {
            $existing = $this->invoiceRepository->findOneBy([
                'company' => $company,
                'idempotencyKey' => $data['idempotencyKey'],
            ]);
            if ($existing) {
                return $existing;
            }
        }

        // Dedup #2 — fuzzy match for clients that DON'T send an idempotency key.
        // Catches retry storms (e.g. external billing service that re-POSTs on
        // a 5xx without a key) by returning the most recent matching draft
        // created in the last hour. Signature: same company + client + currency
        // + total. Production has previously accumulated dozens of duplicates
        // when the API caller retried on a transient failure (BR-RO-030 etc).
        if (!empty($data['clientId']) && isset($data['currency']) && isset($data['total'])) {
            $existing = $this->invoiceRepository->findRecentDraftFingerprint(
                $company,
                $data['clientId'],
                $data['currency'],
                (string) $data['total'],
                3600,
            );
            if ($existing) {
                return $existing;
            }
        }

        // Plan quota — enforced here so every creation path (API, conversions,
        // recurring issuance, Stripe app, ...) is covered, not just the controller.
        $this->assertMonthlyInvoiceLimit($company);

        $invoice = new Invoice();
        $invoice->setCompany($company);
        $invoice->setStatus(DocumentStatus::DRAFT);
        $invoice->setDirection(InvoiceDirection::OUTGOING);

        // Document type
        $docType = isset($data['documentType'])
            ? DocumentType::from($data['documentType'])
            : DocumentType::INVOICE;
        $invoice->setDocumentType($docType);

        // Resolve client
        if (!empty($data['clientId'])) {
            $client = $this->clientRepository->find(Uuid::fromString($data['clientId']));
            if (!$client || !$client->getCompany()?->getId()?->equals($company->getId())) {
                throw new \DomainException('Client not found.');
            }
            $invoice->setClient($client);
            $invoice->setReceiverName($client->getName());
            $invoice->setReceiverCif($client->getCui() ?? $client->getCnp());
            $invoice->snapshotBuyer($client);
        }
        // Allow setting receiver info directly (without a Client entity)
        if (!empty($data['receiverName'])) {
            $invoice->setReceiverName($data['receiverName']);
        }
        if (!empty($data['receiverCif'])) {
            $invoice->setReceiverCif($data['receiverCif']);
        }

        // Sender info from company
        $invoice->setSenderName($company->getName());
        $invoice->setSenderCif((string) $company->getCif());

        // Issue date defaults to today; a past date may be supplied (e.g. backdating
        // a draft for last month's billing), but never a future date — that would
        // be fiscally invalid and ANAF will reject it.
        $issueDate = new \DateTime('today');
        if (isset($data['issueDate']) && $data['issueDate'] !== '') {
            $provided = new \DateTime($data['issueDate']);
            $provided->setTime(0, 0, 0);
            if ($provided > $issueDate) {
                throw new \InvalidArgumentException('issueDate cannot be in the future.');
            }
            $issueDate = $provided;
        }
        $invoice->setIssueDate($issueDate);
        if (isset($data['dueDate'])) {
            $invoice->setDueDate(new \DateTime($data['dueDate']));
        }
        $invoice->setCurrency($data['currency'] ?? $company->getDefaultCurrency());
        if (isset($data['invoiceTypeCode'])) {
            $typeCode = InvoiceTypeCode::tryFrom($data['invoiceTypeCode']);
            if ($typeCode === null) {
                throw new \InvalidArgumentException(sprintf('Invalid invoiceTypeCode: %s', $data['invoiceTypeCode']));
            }
            $invoice->setInvoiceTypeCode($typeCode->value);
        }
        $invoice->setNotes($data['notes'] ?? null);
        $invoice->setPaymentTerms($data['paymentTerms'] ?? null);
        $invoice->setPaymentMethod($data['paymentMethod'] ?? null);
        $invoice->setDeliveryLocation($data['deliveryLocation'] ?? null);
        $invoice->setProjectReference($data['projectReference'] ?? null);

        // New fields
        $invoice->setOrderNumber($data['orderNumber'] ?? null);
        $invoice->setContractNumber($data['contractNumber'] ?? null);
        $invoice->setIssuerName($data['issuerName'] ?? null);
        $invoice->setIssuerId($data['issuerId'] ?? null);
        $invoice->setMentions($data['mentions'] ?? null);
        $invoice->setInternalNote($data['internalNote'] ?? null);
        $invoice->setSalesAgent($data['salesAgent'] ?? null);
        $invoice->setDeputyName($data['deputyName'] ?? null);
        $invoice->setDeputyIdentityCard($data['deputyIdentityCard'] ?? null);
        $invoice->setDeputyAuto($data['deputyAuto'] ?? null);
        $invoice->setIdempotencyKey($data['idempotencyKey'] ?? null);

        // Options
        $invoice->setTvaLaIncasare($data['tvaLaIncasare'] ?? false);
        $invoice->setPlatitorTva($data['platitorTva'] ?? false);

        // Default plataOnline from Stripe Connect paymentEnabledByDefault
        $plataOnlineDefault = false;
        if (!array_key_exists('plataOnline', $data)) {
            $connectAccount = $this->connectAccountRepository->findByCompany($company);
            if ($connectAccount && $connectAccount->isChargesEnabled() && $connectAccount->isPaymentEnabledByDefault()) {
                $plataOnlineDefault = true;
            }
        }
        $invoice->setPlataOnline($data['plataOnline'] ?? $plataOnlineDefault);

        // Client balance
        $invoice->setShowClientBalance($data['showClientBalance'] ?? false);
        $invoice->setClientBalanceExisting($data['clientBalanceExisting'] ?? null);
        $invoice->setClientBalanceOverdue($data['clientBalanceOverdue'] ?? null);

        // e-Factura BT fields
        if (isset($data['taxPointDate'])) {
            $invoice->setTaxPointDate(new \DateTime($data['taxPointDate']));
        }
        $invoice->setTaxPointDateCode($data['taxPointDateCode'] ?? null);
        $invoice->setBuyerReference($data['buyerReference'] ?? null);
        $invoice->setReceivingAdviceReference($data['receivingAdviceReference'] ?? null);
        $invoice->setDespatchAdviceReference($data['despatchAdviceReference'] ?? null);
        $invoice->setTenderOrLotReference($data['tenderOrLotReference'] ?? null);
        $invoice->setInvoicedObjectIdentifier($data['invoicedObjectIdentifier'] ?? null);
        $invoice->setBuyerAccountingReference($data['buyerAccountingReference'] ?? null);
        $invoice->setBusinessProcessType($data['businessProcessType'] ?? null);
        $invoice->setPayeeName($data['payeeName'] ?? null);
        $invoice->setPayeeIdentifier($data['payeeIdentifier'] ?? null);
        $invoice->setPayeeLegalRegistrationIdentifier($data['payeeLegalRegistrationIdentifier'] ?? null);
        $invoice->setPayeeBankAccount($data['payeeBankAccount'] ?? null);
        $invoice->setPayeeBankName($data['payeeBankName'] ?? null);

        if (isset($data['language'])) {
            $invoice->setLanguage($data['language']);
        }

        if (isset($data['exchangeRate'])) {
            $invoice->setExchangeRate($data['exchangeRate']);
        }

        // UBL extensions
        if (isset($data['ublExtensions'])) {
            $invoice->setUblExtensions(
                $this->ublExtensionsValidator->validateDocumentExtensions($data['ublExtensions'])
            );
        }

        // Schedule email on issue
        if (!empty($data['scheduledEmailAt'])) {
            $invoice->setScheduledEmailAt(new \DateTimeImmutable($data['scheduledEmailAt']));
        }

        // Link to parent document (for refund)
        if (!empty($data['parentDocumentId'])) {
            $parentInvoice = $this->invoiceRepository->find(Uuid::fromString($data['parentDocumentId']));
            if ($parentInvoice && $parentInvoice->getCompany()?->getId()->equals($company->getId())) {
                $invoice->setParentDocument($parentInvoice);
            }
        }

        // Link to DocumentSeries (number assigned at submit/finalize, not at creation)
        if (!empty($data['documentSeriesId'])) {
            $series = $this->documentSeriesRepository->find(Uuid::fromString($data['documentSeriesId']));
            if ($series && $series->getCompany()?->getId()->equals($company->getId())) {
                $invoice->setDocumentSeries($series);
            }
        } else {
            // Auto-assign the default series for this document type
            $defaultSeries = $this->documentSeriesRepository->findDefaultByType($company, $docType->value);
            if ($defaultSeries) {
                $invoice->setDocumentSeries($defaultSeries);
            }
        }

        // Draft invoices get a temporary number
        $invoice->setNumber('DRAFT-' . substr(Uuid::v7()->toRfc4122(), 0, 8));

        // Create lines
        $this->setLines($invoice, $data['lines'] ?? []);

        // Opt-in: auto-apply reverse charge / OSS VAT rules
        if (!empty($data['autoApplyVatRules'])) {
            if (array_key_exists('vatIncluded', $data)) {
                foreach ($invoice->getLines() as $line) {
                    $line->setVatIncluded((bool) $data['vatIncluded']);
                }
            }
            $invoiceClient = $invoice->getClient();
            if ($invoiceClient) {
                $this->applyVatRules($invoice, $invoiceClient, $company);
            }
            // Recalculate line totals after VAT rules may have changed rates
            foreach ($invoice->getLines() as $line) {
                $this->calculateLineTotals($line);
            }
        }

        // Recalculate totals
        $this->recalculateTotals($invoice);

        // Auto-settle negative invoices (refunds) — balance should be 0
        if (bccomp($invoice->getTotal(), '0', 2) < 0) {
            $invoice->setAmountPaid($invoice->getTotal());
        }

        // Add document event
        $event = new DocumentEvent();
        $event->setNewStatus(DocumentStatus::DRAFT);
        $event->setCreatedBy($user);
        $event->setMetadata(['action' => 'created']);
        $invoice->addEvent($event);

        $this->entityManager->persist($invoice);
        $this->entityManager->flush();

        $this->eventDispatcher->dispatch(new InvoiceCreatedEvent($invoice), InvoiceCreatedEvent::NAME);

        return $invoice;
    }

    public function update(Invoice $invoice, array $data, User $user): Invoice
    {
        if (!$invoice->isEditable()) {
            throw new \DomainException('Invoice is not editable.');
        }

        $rateBasis = $this->exchangeRateBasis($invoice);

        // Update scalar fields
        if (isset($data['issueDate'])) {
            $invoice->setIssueDate(new \DateTime($data['issueDate']));
        }
        if (isset($data['dueDate'])) {
            $invoice->setDueDate(new \DateTime($data['dueDate']));
        }
        if (isset($data['currency'])) {
            $invoice->setCurrency($data['currency']);
        }
        if (array_key_exists('notes', $data)) {
            $invoice->setNotes($data['notes']);
        }
        if (array_key_exists('paymentTerms', $data)) {
            $invoice->setPaymentTerms($data['paymentTerms']);
        }
        if (array_key_exists('paymentMethod', $data)) {
            $invoice->setPaymentMethod($data['paymentMethod']);
        }
        if (array_key_exists('deliveryLocation', $data)) {
            $invoice->setDeliveryLocation($data['deliveryLocation']);
        }
        if (array_key_exists('projectReference', $data)) {
            $invoice->setProjectReference($data['projectReference']);
        }
        if (isset($data['documentType'])) {
            $invoice->setDocumentType(DocumentType::from($data['documentType']));
        }
        if (array_key_exists('invoiceTypeCode', $data)) {
            if ($data['invoiceTypeCode'] !== null) {
                $typeCode = InvoiceTypeCode::tryFrom($data['invoiceTypeCode']);
                if ($typeCode === null) {
                    throw new \InvalidArgumentException(sprintf('Invalid invoiceTypeCode: %s', $data['invoiceTypeCode']));
                }
                $invoice->setInvoiceTypeCode($typeCode->value);
            } else {
                $invoice->setInvoiceTypeCode(null);
            }
        }

        // Update new fields
        if (array_key_exists('orderNumber', $data)) {
            $invoice->setOrderNumber($data['orderNumber']);
        }
        if (array_key_exists('contractNumber', $data)) {
            $invoice->setContractNumber($data['contractNumber']);
        }
        if (array_key_exists('issuerName', $data)) {
            $invoice->setIssuerName($data['issuerName']);
        }
        if (array_key_exists('issuerId', $data)) {
            $invoice->setIssuerId($data['issuerId']);
        }
        if (array_key_exists('mentions', $data)) {
            $invoice->setMentions($data['mentions']);
        }
        if (array_key_exists('internalNote', $data)) {
            $invoice->setInternalNote($data['internalNote']);
        }
        if (array_key_exists('salesAgent', $data)) {
            $invoice->setSalesAgent($data['salesAgent']);
        }
        if (array_key_exists('deputyName', $data)) {
            $invoice->setDeputyName($data['deputyName']);
        }
        if (array_key_exists('deputyIdentityCard', $data)) {
            $invoice->setDeputyIdentityCard($data['deputyIdentityCard']);
        }
        if (array_key_exists('deputyAuto', $data)) {
            $invoice->setDeputyAuto($data['deputyAuto']);
        }

        // Options
        if (array_key_exists('tvaLaIncasare', $data)) {
            $invoice->setTvaLaIncasare((bool) $data['tvaLaIncasare']);
        }
        if (array_key_exists('platitorTva', $data)) {
            $invoice->setPlatitorTva((bool) $data['platitorTva']);
        }
        if (array_key_exists('plataOnline', $data)) {
            $invoice->setPlataOnline((bool) $data['plataOnline']);
        }

        // Client balance
        if (array_key_exists('showClientBalance', $data)) {
            $invoice->setShowClientBalance((bool) $data['showClientBalance']);
        }
        if (array_key_exists('clientBalanceExisting', $data)) {
            $invoice->setClientBalanceExisting($data['clientBalanceExisting']);
        }
        if (array_key_exists('clientBalanceOverdue', $data)) {
            $invoice->setClientBalanceOverdue($data['clientBalanceOverdue']);
        }

        // e-Factura BT fields
        if (array_key_exists('taxPointDate', $data)) {
            $invoice->setTaxPointDate($data['taxPointDate'] ? new \DateTime($data['taxPointDate']) : null);
        }
        if (array_key_exists('taxPointDateCode', $data)) {
            $invoice->setTaxPointDateCode($data['taxPointDateCode']);
        }
        if (array_key_exists('buyerReference', $data)) {
            $invoice->setBuyerReference($data['buyerReference']);
        }
        if (array_key_exists('receivingAdviceReference', $data)) {
            $invoice->setReceivingAdviceReference($data['receivingAdviceReference']);
        }
        if (array_key_exists('despatchAdviceReference', $data)) {
            $invoice->setDespatchAdviceReference($data['despatchAdviceReference']);
        }
        if (array_key_exists('tenderOrLotReference', $data)) {
            $invoice->setTenderOrLotReference($data['tenderOrLotReference']);
        }
        if (array_key_exists('invoicedObjectIdentifier', $data)) {
            $invoice->setInvoicedObjectIdentifier($data['invoicedObjectIdentifier']);
        }
        if (array_key_exists('buyerAccountingReference', $data)) {
            $invoice->setBuyerAccountingReference($data['buyerAccountingReference']);
        }
        if (array_key_exists('businessProcessType', $data)) {
            $invoice->setBusinessProcessType($data['businessProcessType']);
        }
        if (array_key_exists('payeeName', $data)) {
            $invoice->setPayeeName($data['payeeName']);
        }
        if (array_key_exists('payeeIdentifier', $data)) {
            $invoice->setPayeeIdentifier($data['payeeIdentifier']);
        }
        if (array_key_exists('payeeLegalRegistrationIdentifier', $data)) {
            $invoice->setPayeeLegalRegistrationIdentifier($data['payeeLegalRegistrationIdentifier']);
        }
        if (array_key_exists('payeeBankAccount', $data)) {
            $invoice->setPayeeBankAccount($data['payeeBankAccount']);
        }
        if (array_key_exists('payeeBankName', $data)) {
            $invoice->setPayeeBankName($data['payeeBankName']);
        }

        // UBL extensions
        if (array_key_exists('ublExtensions', $data)) {
            $invoice->setUblExtensions(
                $this->ublExtensionsValidator->validateDocumentExtensions($data['ublExtensions'])
            );
        }

        if (isset($data['language'])) {
            $invoice->setLanguage($data['language']);
        }
        if ($invoice->getDirection() === InvoiceDirection::OUTGOING) {
            if (array_key_exists('exchangeRate', $data)) {
                $invoice->setExchangeRate($data['exchangeRate']);
            } elseif ($this->exchangeRateBasis($invoice) !== $rateBasis) {
                $invoice->setExchangeRate(null); // the stored rate was for another day or currency
            }
            // A draft gets its rate when it is issued
            if ($invoice->getStatus() !== DocumentStatus::DRAFT) {
                $this->fixExchangeRate($invoice);
            }
        } elseif (isset($data['exchangeRate'])) {
            $invoice->setExchangeRate($data['exchangeRate']);
        }

        // Schedule email on issue
        if (array_key_exists('scheduledEmailAt', $data)) {
            $invoice->setScheduledEmailAt(
                $data['scheduledEmailAt'] ? new \DateTimeImmutable($data['scheduledEmailAt']) : null
            );
        }

        // Update client
        if (isset($data['clientId'])) {
            $client = $this->clientRepository->find(Uuid::fromString($data['clientId']));
            if (!$client || !$client->getCompany()?->getId()?->equals($invoice->getCompany()?->getId())) {
                throw new \DomainException('Client not found.');
            }
            $invoice->setClient($client);
            $invoice->setReceiverName($client->getName());
            $invoice->setReceiverCif($client->getCui() ?? $client->getCnp());
            $invoice->snapshotBuyer($client);
        }
        // Manual receiver info (when no client entity selected)
        if (!isset($data['clientId'])) {
            if (!empty($data['receiverName'])) {
                $invoice->setReceiverName($data['receiverName']);
            }
            if (!empty($data['receiverCif'])) {
                $invoice->setReceiverCif($data['receiverCif']);
            }
        }

        // Allow series change on draft invoices
        if (isset($data['documentSeriesId']) && $invoice->getStatus() === DocumentStatus::DRAFT) {
            $series = $this->documentSeriesRepository->find(Uuid::fromString($data['documentSeriesId']));
            if ($series && $series->getCompany()?->getId()->equals($invoice->getCompany()->getId())) {
                $invoice->setDocumentSeries($series);
            }
        }

        // Replace lines (orphanRemoval handles cleanup)
        if (isset($data['lines'])) {
            $invoice->clearLines();
            $this->entityManager->flush(); // flush to trigger orphanRemoval
            $this->setLines($invoice, $data['lines']);
        }

        // Opt-in: auto-apply reverse charge / OSS VAT rules
        if (!empty($data['autoApplyVatRules'])) {
            if (array_key_exists('vatIncluded', $data)) {
                foreach ($invoice->getLines() as $line) {
                    $line->setVatIncluded((bool) $data['vatIncluded']);
                }
            }
            $invoiceClient = $invoice->getClient();
            $company = $invoice->getCompany();
            if ($invoiceClient && $company) {
                $this->applyVatRules($invoice, $invoiceClient, $company);
            }
            // Recalculate line totals after VAT rules may have changed rates
            foreach ($invoice->getLines() as $line) {
                $this->calculateLineTotals($line);
            }
        }

        // Recalculate totals
        $this->recalculateTotals($invoice);

        // Auto-settle negative invoices (refunds) — balance should be 0
        if (bccomp($invoice->getTotal(), '0', 2) < 0) {
            $invoice->setAmountPaid($invoice->getTotal());
        }

        // Invalidate cached XML — it must be regenerated to reflect changes
        $invoice->setXmlPath(null);

        $this->entityManager->flush();

        return $invoice;
    }

    /**
     * Propagate client changes to all editable invoices for that client.
     * Updates receiver identity and reapplies VAT rules (reverse charge / OSS).
     *
     * By default only touches invoices issued in the current month (automatic propagation
     * on client edit). Pass $currentMonthOnly = false for an explicit resync that also
     * rewrites older invoices not yet uploaded to ANAF.
     *
     * @return int Number of invoices updated
     */
    public function propagateClientChanges(\App\Entity\Client $client, Company $company, bool $currentMonthOnly = true): int
    {
        $invoices = $this->invoiceRepository->findEditableByClient($company, $client, $currentMonthOnly);
        $count = 0;

        foreach ($invoices as $invoice) {
            $this->applyClientDataToInvoice($invoice, $client, $company);
            $count++;
        }

        if ($count > 0) {
            $this->entityManager->flush();
        }

        return $count;
    }

    /**
     * Resync a single invoice with its client's current profile data.
     * Only allowed for invoices not yet uploaded to ANAF (or rejected) and not cancelled.
     *
     * @throws \DomainException when the invoice has no client or is not editable
     */
    public function syncInvoiceWithClient(Invoice $invoice): void
    {
        $client = $invoice->getClient();
        $company = $invoice->getCompany();
        if (!$client || !$company) {
            throw new \DomainException('Invoice has no linked client.');
        }

        $blocked = [DocumentStatus::CANCELLED, DocumentStatus::SENT_TO_PROVIDER];
        $isEditable = !\in_array($invoice->getStatus(), $blocked, true)
            && ($invoice->getStatus() === DocumentStatus::REJECTED || $invoice->getAnafUploadId() === null);
        if (!$isEditable) {
            throw new \DomainException('Invoice was already submitted to ANAF and cannot be resynced.');
        }

        $this->applyClientDataToInvoice($invoice, $client, $company);
        $this->entityManager->flush();
    }

    private function applyClientDataToInvoice(Invoice $invoice, \App\Entity\Client $client, Company $company): void
    {
        $invoice->setReceiverName($client->getName());
        $invoice->setReceiverCif($client->getCui() ?? $client->getCnp());
        $invoice->snapshotBuyer($client);
        // Invalidate cached files — both XML and PDF embed the buyer identity
        $invoice->setXmlPath(null);
        $invoice->setPdfPath(null);

        // A synced document (file import, ANAF sync) was issued elsewhere and its
        // amounts are the source's. Imported lines can carry lineTotal 0.00 next
        // to a correct header total, so summing them here wiped the invoice to 0.
        // Only the buyer identity follows the client.
        if ($invoice->getStatus() === DocumentStatus::SYNCED) {
            return;
        }

        // Reapply VAT rules based on updated client data, then recompute each line:
        // the header totals are a sum of the lines' stored lineTotal / vatAmount.
        $this->applyVatRules($invoice, $client, $company);
        foreach ($invoice->getLines() as $line) {
            $this->calculateLineTotals($line);
        }
        $this->recalculateTotals($invoice);
    }

    public function delete(Invoice $invoice): void
    {
        if (!$invoice->isDeletable()) {
            throw new \DomainException('Invoice cannot be deleted.');
        }

        // Decrement series number if invoice was not sent to SPV and holds the latest number
        $series = $invoice->getDocumentSeries();
        if ($series && $invoice->getAnafUploadId() === null) {
            $prefix = $series->getPrefix();
            $number = $invoice->getNumber();
            if ($prefix && $number && str_starts_with($number, $prefix)) {
                $sequenceStr = substr($number, strlen($prefix));
                $sequenceNum = (int) $sequenceStr;
                if ($sequenceNum > 0 && $sequenceNum === $series->getCurrentNumber()) {
                    $this->entityManager->wrapInTransaction(function () use ($series, $sequenceNum) {
                        $this->entityManager->lock($series, LockMode::PESSIMISTIC_WRITE);
                        $this->entityManager->refresh($series);
                        // Re-check after lock in case of concurrent changes
                        if ($series->getCurrentNumber() === $sequenceNum) {
                            $series->setCurrentNumber($sequenceNum - 1);
                        }
                    });
                }
            }
        }

        $invoice->setDeletedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
    }

    /**
     * Issue a draft invoice: assign final number from series, change status to ISSUED.
     * If company has efacturaDelayHours set, schedules for automatic ANAF submission.
     * If null (default), no automatic submission — user must submit manually.
     */
    public function issue(Invoice $invoice, User $user): void
    {
        if ($invoice->getStatus() !== DocumentStatus::DRAFT) {
            throw new \DomainException('Only draft invoices can be issued.');
        }

        // Partner rule: a blocked client cannot be invoiced (storno of an existing invoice still can)
        $blockedClient = $invoice->getClient();
        if ($blockedClient?->isBlocked() && $invoice->getParentDocument() === null) {
            throw new \DomainException(\App\Service\Partner\PartnerRulesService::blockedMessage($blockedClient));
        }

        // Assign final number from DocumentSeries with pessimistic lock
        $series = $invoice->getDocumentSeries();
        if (!$series) {
            // Auto-assign default series if none was set
            $company = $invoice->getCompany();
            $docType = $invoice->getDocumentType()?->value ?? 'invoice';
            if ($company) {
                $series = $this->documentSeriesRepository->findDefaultByType($company, $docType);
                if ($series) {
                    $invoice->setDocumentSeries($series);
                }
            }
        }
        if (!$series) {
            throw new \DomainException('Nu se poate emite factura fără o serie de document. Creați o serie în setări.');
        }

        // Before the series lock: this may call BNR
        $this->fixExchangeRate($invoice);

        $this->entityManager->wrapInTransaction(function () use ($series, $invoice) {
            $this->entityManager->lock($series, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($series);
            $newNumber = $series->getCurrentNumber() + 1;
            $series->setCurrentNumber($newNumber);
            $invoice->setNumber($series->getPrefix() . str_pad((string) $newNumber, 4, '0', STR_PAD_LEFT));
        });

        $isRefund = $invoice->getParentDocument() !== null;
        $isNonPositiveTotal = bccomp($invoice->getTotal(), '0', 2) <= 0;
        $previousStatus = $invoice->getStatus();
        $newStatus = $isRefund ? DocumentStatus::REFUND : DocumentStatus::ISSUED;
        $invoice->setStatus($newStatus);

        // Mark parent invoice as refunded
        if ($isRefund) {
            $parent = $invoice->getParentDocument();
            $parentPrevStatus = $parent->getStatus();
            $parent->setStatus(DocumentStatus::REFUNDED);

            $parentEvent = new DocumentEvent();
            $parentEvent->setPreviousStatus($parentPrevStatus);
            $parentEvent->setNewStatus(DocumentStatus::REFUNDED);
            $parentEvent->setCreatedBy($user);
            $parentEvent->setMetadata([
                'action' => 'refunded',
                'refundInvoiceId' => $invoice->getId()?->toRfc4122(),
            ]);
            $parent->addEvent($parentEvent);
        }

        // Auto-settle storno / credit notes / any zero- or negative-total invoice — no payment to collect
        if ($isRefund || $isNonPositiveTotal) {
            $invoice->setAmountPaid($invoice->getTotal());
            $invoice->setPaidAt(new \DateTimeImmutable());

            if ($isRefund) {
                $invoice->setPaymentMethod($invoice->getParentDocument()->getPaymentMethod());
            }

            $settlementEvent = new DocumentEvent();
            $settlementEvent->setNewStatus($newStatus);
            $settlementEvent->setCreatedBy($user);
            $settlementEvent->setMetadata([
                'action' => 'payment_recorded',
                'amount' => $invoice->getTotal(),
                'paymentMethod' => $invoice->getPaymentMethod(),
                'amountPaid' => $invoice->getAmountPaid(),
                'balance' => $invoice->getBalance(),
                'auto' => true,
            ]);
            $invoice->addEvent($settlementEvent);
        }

        // Schedule ANAF submission based on company delay (cron picks it up)
        // null = disabled, user must submit manually
        // Only schedule for invoices with Romanian clients (ANAF e-Factura is only for RO recipients)
        $company = $invoice->getCompany();
        $delayHours = $company?->getEfacturaDelayHours();
        $clientCountry = $invoice->getClient()?->getCountry();
        if ($delayHours !== null && ($clientCountry === null || $clientCountry === 'RO')) {
            $invoice->setScheduledSendAt($this->computeSpvSubmissionTime($delayHours));
        }

        // Add document event
        $event = new DocumentEvent();
        $event->setPreviousStatus($previousStatus);
        $event->setNewStatus($newStatus);
        $event->setCreatedBy($user);
        $event->setMetadata([
            'action' => $isRefund ? 'refund_issued' : 'issued',
            'efacturaDelayHours' => $delayHours,
            'scheduledSendAt' => $invoice->getScheduledSendAt()?->format('c'),
        ]);
        $invoice->addEvent($event);

        $this->entityManager->flush();

        $this->eventDispatcher->dispatch(new InvoiceIssuedEvent($invoice), InvoiceIssuedEvent::NAME);
    }

    /**
     * Store the rate of a foreign-currency invoice, so the PDF, the XML and the declarations keep
     * using the same one. A rate already on the invoice stays. When no rate source answers the
     * field stays empty and the invoice is issued anyway.
     */
    private function fixExchangeRate(Invoice $invoice): void
    {
        if (strtoupper($invoice->getCurrency()) === 'RON' || (float) $invoice->getExchangeRate() > 0.0) {
            return;
        }
        $invoice->setExchangeRate($this->exchangeRateService->getInvoiceRate($invoice));
    }

    /** What the rate of an invoice depends on: the currency and the tax date. */
    private function exchangeRateBasis(Invoice $invoice): string
    {
        return strtoupper($invoice->getCurrency()) . ' ' . ExchangeRateService::taxDate($invoice)->format('Y-m-d');
    }

    /**
     * Submit an already-issued invoice to ANAF immediately (manual trigger).
     */
    public function submitToAnaf(Invoice $invoice, User $user): void
    {
        $status = $invoice->getStatus();

        // Only invoices for Romanian clients can be submitted to ANAF
        $clientCountry = $invoice->getClient()?->getCountry();
        if ($clientCountry !== null && $clientCountry !== 'RO') {
            throw new \DomainException('Facturile pentru clienti din afara Romaniei nu se trimit la ANAF.');
        }

        // Block draft, cancelled, refunded, and already-in-progress submissions
        $blockedStatuses = [DocumentStatus::DRAFT, DocumentStatus::CANCELLED, DocumentStatus::REFUNDED, DocumentStatus::SENT_TO_PROVIDER, DocumentStatus::SYNCED, DocumentStatus::VALIDATED];
        if (in_array($status, $blockedStatuses, true)) {
            throw new \DomainException('Factura nu poate fi trimisa in SPV (status: ' . $status->value . ').');
        }

        if ($status !== DocumentStatus::REJECTED && $invoice->getAnafUploadId()) {
            throw new \DomainException('Factura a fost deja trimisa la ANAF.');
        }

        // Check for valid ANAF token before proceeding
        $company = $invoice->getCompany();
        if ($company && $this->anafTokenResolver->resolve($company) === null) {
            throw new \DomainException('No valid ANAF token found for this company. Add a token from Settings → ANAF.');
        }

        // Reset upload ID for rejected invoices being resubmitted
        if ($status === DocumentStatus::REJECTED) {
            $invoice->setAnafUploadId(null);
        }

        // Mark as sent_to_provider immediately to prevent editing during submission
        $invoice->setStatus(DocumentStatus::SENT_TO_PROVIDER);

        // Clear any scheduled send — we're sending now
        $invoice->setScheduledSendAt(null);

        // Add document event
        $event = new DocumentEvent();
        $event->setPreviousStatus($status);
        $event->setNewStatus(DocumentStatus::SENT_TO_PROVIDER);
        $event->setCreatedBy($user);
        $event->setMetadata(['action' => 'submitted_to_anaf']);
        $invoice->addEvent($event);

        $this->entityManager->flush();

        $this->eventDispatcher->dispatch(new InvoiceSentToProviderEvent($invoice), InvoiceSentToProviderEvent::NAME);

        $this->messageBus->dispatch(
            new SubmitEInvoiceMessage(
                invoiceId: (string) $invoice->getId(),
                provider: EInvoiceProvider::ANAF->value,
            ),
        );
    }

    /**
     * Legacy: issue + auto-submit in one step (used by old /submit endpoint).
     */
    public function submit(Invoice $invoice, User $user): void
    {
        $this->issue($invoice, $user);
    }

    /**
     * Submit an invoice to a foreign e-invoicing provider (XRechnung, SDI, KSeF, Factur-X).
     */
    public function submitToEInvoice(Invoice $invoice, EInvoiceProvider $provider, User $user): void
    {
        $status = $invoice->getStatus();

        $blockedStatuses = [DocumentStatus::DRAFT, DocumentStatus::CANCELLED];
        if (in_array($status, $blockedStatuses, true)) {
            throw new \DomainException('Invoice cannot be submitted to e-invoicing (status: ' . $status->value . ').');
        }

        $previousStatus = $status;
        $invoice->setStatus(DocumentStatus::SENT_TO_PROVIDER);

        $event = new DocumentEvent();
        $event->setPreviousStatus($previousStatus);
        $event->setNewStatus(DocumentStatus::SENT_TO_PROVIDER);
        $event->setCreatedBy($user);
        $event->setMetadata([
            'action' => 'submitted_to_einvoice',
            'provider' => $provider->value,
        ]);
        $invoice->addEvent($event);

        $this->entityManager->flush();

        $this->eventDispatcher->dispatch(new InvoiceSentToProviderEvent($invoice), InvoiceSentToProviderEvent::NAME);

        $this->messageBus->dispatch(
            new SubmitEInvoiceMessage(
                invoiceId: (string) $invoice->getId(),
                provider: $provider->value,
            )
        );
    }

    public function cancel(Invoice $invoice, ?string $reason, User $user): void
    {
        $status = $invoice->getStatus();

        if ($status === DocumentStatus::ISSUED && $invoice->getAnafUploadId() !== null) {
            throw new \DomainException('Factura a fost deja trimisa la ANAF si nu mai poate fi anulata.');
        }

        if (!in_array($status, [DocumentStatus::DRAFT, DocumentStatus::ISSUED], true)) {
            throw new \DomainException('Doar facturile ciorna sau emise pot fi anulate.');
        }

        $previousStatus = $status;
        $invoice->setStatus(DocumentStatus::CANCELLED);
        $invoice->setCancelledAt(new \DateTimeImmutable());
        $invoice->setCancellationReason($reason);
        $invoice->setScheduledSendAt(null);
        $invoice->setScheduledEmailAt(null);

        // Add document event
        $event = new DocumentEvent();
        $event->setPreviousStatus($previousStatus);
        $event->setNewStatus(DocumentStatus::CANCELLED);
        $event->setCreatedBy($user);
        $event->setMetadata([
            'action' => 'cancelled',
            'reason' => $reason,
            'cancelledFromStatus' => $previousStatus->value,
        ]);
        $invoice->addEvent($event);

        $this->entityManager->flush();
    }

    public function restore(Invoice $invoice, User $user): void
    {
        if ($invoice->getStatus() !== DocumentStatus::CANCELLED) {
            throw new \DomainException('Doar facturile anulate pot fi restaurate.');
        }

        $previousStatus = $invoice->getStatus();
        $invoice->setStatus(DocumentStatus::DRAFT);
        $invoice->setCancelledAt(null);
        $invoice->setCancellationReason(null);

        // Add document event
        $event = new DocumentEvent();
        $event->setPreviousStatus($previousStatus);
        $event->setNewStatus(DocumentStatus::DRAFT);
        $event->setCreatedBy($user);
        $event->setMetadata(['action' => 'restored']);
        $invoice->addEvent($event);

        $this->entityManager->flush();
    }

    /**
     * Build a storno (reversal) of an outgoing invoice: a negative-quantity copy
     * of the original, in the original's series and document type, carrying the
     * same per-line VAT rates and buyer identity. Pass $ratio (0,1] to reverse a
     * proportional part of the original (partial refund); null reverses in full.
     */
    public function createStorno(
        Invoice $invoice,
        User $user,
        ?string $ratio = null,
        ?string $idempotencyKey = null,
    ): Invoice {
        $this->assertMonthlyInvoiceLimit($invoice->getCompany());

        $storno = new Invoice();
        $storno->setCompany($invoice->getCompany());
        $storno->setClient($invoice->getClient());
        $storno->setCurrency($invoice->getCurrency());
        $storno->setExchangeRate($invoice->getExchangeRate());
        $storno->setSenderName($invoice->getSenderName());
        $storno->setSenderCif($invoice->getSenderCif());

        $parentSnapshot = $invoice->getBuyerSnapshot();
        $storno->setBuyerSnapshot($parentSnapshot);
        if ($parentSnapshot) {
            $storno->setReceiverName($parentSnapshot['name'] ?? $invoice->getReceiverName());
            $storno->setReceiverCif($parentSnapshot['cui'] ?? $parentSnapshot['cnp'] ?? $invoice->getReceiverCif());
        } else {
            $storno->setReceiverName($invoice->getReceiverName());
            $storno->setReceiverCif($invoice->getReceiverCif());
        }

        $storno->setParentDocument($invoice);
        $storno->setDocumentSeries($invoice->getDocumentSeries());
        $storno->setStatus(DocumentStatus::DRAFT);
        $storno->setDirection(InvoiceDirection::OUTGOING);
        $storno->setDocumentType($invoice->getDocumentType());
        $storno->setIssueDate(new \DateTime());

        $originalNumber = $invoice->getNumber() ?? (string) $invoice->getId();
        $originalDate = $invoice->getIssueDate()?->format('d.m.Y') ?? '';
        $storno->setNotes(sprintf('Storno factura #%s din %s', $originalNumber, $originalDate));

        $storno->setPaymentTerms($invoice->getPaymentTerms());
        $storno->setDeliveryLocation($invoice->getDeliveryLocation());
        $storno->setProjectReference($invoice->getProjectReference());
        $storno->setTvaLaIncasare($invoice->isTvaLaIncasare());
        $storno->setPlatitorTva($invoice->isPlatitorTva());
        $storno->setPlataOnline($invoice->isPlataOnline());
        $storno->setOrderNumber($invoice->getOrderNumber());
        $storno->setContractNumber($invoice->getContractNumber());
        $storno->setBuyerReference($invoice->getBuyerReference());
        $storno->setBusinessProcessType($invoice->getBusinessProcessType());
        $storno->setPayeeName($invoice->getPayeeName());
        $storno->setPayeeIdentifier($invoice->getPayeeIdentifier());
        $storno->setPayeeLegalRegistrationIdentifier($invoice->getPayeeLegalRegistrationIdentifier());

        $origExtensions = $invoice->getUblExtensions();
        if ($origExtensions) {
            $stornoExtensions = [];
            foreach (['invoicePeriod', 'delivery', 'additionalDocumentReferences'] as $key) {
                if (!empty($origExtensions[$key])) {
                    $stornoExtensions[$key] = $origExtensions[$key];
                }
            }
            if ($stornoExtensions) {
                $storno->setUblExtensions($stornoExtensions);
            }
        }

        if ($idempotencyKey !== null) {
            $storno->setIdempotencyKey($idempotencyKey);
        }

        $storno->setNumber('DRAFT-' . substr(Uuid::v7()->toRfc4122(), 0, 8));

        $position = 1;
        foreach ($invoice->getLines() as $originalLine) {
            $stornoLine = new InvoiceLine();
            $stornoLine->setPosition($position++);
            $stornoLine->setDescription($originalLine->getDescription() ?? '');

            $negatedQty = bcmul($originalLine->getQuantity(), '-1', 4);
            if ($ratio !== null) {
                $negatedQty = bcmul($negatedQty, $ratio, 4);
            }
            $stornoLine->setQuantity($negatedQty);
            $stornoLine->setUnitOfMeasure($originalLine->getUnitOfMeasure());
            $stornoLine->setUnitPrice($originalLine->getUnitPrice());
            $stornoLine->setVatRate($originalLine->getVatRate());
            $stornoLine->setVatCategoryCode($originalLine->getVatCategoryCode());
            $stornoLine->setDiscount($originalLine->getDiscount());
            $stornoLine->setDiscountPercent($originalLine->getDiscountPercent());
            $stornoLine->setVatIncluded($originalLine->isVatIncluded());
            $stornoLine->setProductCode($originalLine->getProductCode());

            $qty = (float) $negatedQty;
            $price = (float) $stornoLine->getUnitPrice();
            $discount = (float) $stornoLine->getDiscount();

            if ($stornoLine->isVatIncluded()) {
                $vatRate = (float) $stornoLine->getVatRate();
                $grossTotal = ($qty * $price) - $discount;
                $lineNet = $grossTotal / (1 + $vatRate / 100);
                $vatAmount = $grossTotal - $lineNet;
            } else {
                $lineNet = ($qty * $price) - $discount;
                $vatAmount = $lineNet * ((float) $stornoLine->getVatRate() / 100);
            }

            $stornoLine->setLineTotal(number_format($lineNet, 2, '.', ''));
            $stornoLine->setVatAmount(number_format($vatAmount, 2, '.', ''));

            $storno->addLine($stornoLine);
        }

        $subtotal = '0.00';
        $vatTotal = '0.00';
        $discountTotal = '0.00';
        foreach ($storno->getLines() as $line) {
            $subtotal = bcadd($subtotal, $line->getLineTotal(), 2);
            $vatTotal = bcadd($vatTotal, $line->getVatAmount(), 2);
            $discountTotal = bcadd($discountTotal, $line->getDiscount(), 2);
        }
        $storno->setSubtotal($subtotal);
        $storno->setVatTotal($vatTotal);
        $storno->setDiscount($discountTotal);
        $storno->setTotal(bcadd($subtotal, $vatTotal, 2));

        $event = new DocumentEvent();
        $event->setNewStatus(DocumentStatus::DRAFT);
        $event->setCreatedBy($user);
        $event->setMetadata([
            'action' => 'storno_created',
            'originalInvoiceId' => (string) $invoice->getId(),
            'originalInvoiceNumber' => $originalNumber,
        ]);
        $storno->addEvent($event);

        $this->entityManager->persist($storno);
        $this->entityManager->flush();

        return $storno;
    }

    /**
     * Auto-apply reverse charge or OSS VAT rules to invoice lines.
     * Only called when the caller opts in via autoApplyVatRules: true.
     */
    private function applyVatRules(Invoice $invoice, \App\Entity\Client $client, Company $company): void
    {
        // Rule 1: Reverse charge — foreign VIES-valid client + company has EU VAT
        if (ReverseChargeHelper::shouldApplyReverseCharge($client, $company)) {
            foreach ($invoice->getLines() as $line) {
                if ($line->getVatCategoryCode() === 'S') {
                    $line->setVatCategoryCode('AE');
                    $line->setVatRate('0.00');
                }
            }
            return;
        }

        // Rule 2: OSS — company is OSS + foreign EU client + not VIES valid
        if (
            $company->isOss()
            && $client->getCountry() !== 'RO'
            && in_array($client->getCountry(), self::EU_COUNTRY_CODES, true)
            && $client->isViesValid() !== true
        ) {
            $allRates = $this->euVatRateService->getAllRates($client->getCountry());
            if ($allRates !== null) {
                // Build a set of valid destination country rates
                $validRates = [];
                foreach ($allRates as $rateVal) {
                    $validRates[] = number_format((float) $rateVal, 2, '.', '');
                }
                $standardRate = isset($allRates['standard']) ? number_format((float) $allRates['standard'], 2, '.', '') : null;

                foreach ($invoice->getLines() as $line) {
                    if ($line->getVatCategoryCode() === 'S') {
                        // If the line's rate is not a valid destination country rate, default to standard
                        if (!in_array($line->getVatRate(), $validRates, true) && $standardRate !== null) {
                            $line->setVatRate($standardRate);
                        }
                    }
                }
            }
            return;
        }

        // Non-EU clients: set VAT rate to 0% and category to Z (zero rate)
        if ($client->getCountry() !== 'RO' && !in_array($client->getCountry(), self::EU_COUNTRY_CODES, true)) {
            foreach ($invoice->getLines() as $line) {
                $line->setVatRate('0.00');
                $line->setVatCategoryCode('Z');
            }
        }
    }

    private function setLines(Invoice $invoice, array $linesData): void
    {
        $company = $invoice->getCompany();

        foreach ($linesData as $i => $lineData) {
            $line = new InvoiceLine();
            $this->populateLineFields($line, $lineData, $i + 1, $company);

            // Link product by productId or productCode, auto-creating if needed
            $product = null;
            if (!empty($lineData['productId'])) {
                $product = $this->productRepository->find(Uuid::fromString($lineData['productId']));
                if (!$product || !$product->getCompany()?->getId()?->equals($company?->getId())) {
                    throw new \DomainException('Product not found.');
                }
            } elseif ($line->getProductCode() && $company) {
                $product = $this->productRepository->findOneBy([
                    'company' => $company,
                    'code' => $line->getProductCode(),
                ]);
            }

            if ($product === null && $company && $line->getDescription()) {
                $product = $this->findOrCreateProductFromLine($company, $invoice, $line);
            }

            if ($product) {
                $line->setProduct($product);
                $this->rememberSupplierProduct($invoice, $line, $lineData, $product);
            }

            $invoice->addLine($line);
        }
    }

    /**
     * On a received invoice, the product chosen for a line (explicitly, by id) becomes the
     * supplier's mapping for that barcode / supplier code / description, so the next sync
     * from the same supplier lands on it instead of creating a duplicate.
     */
    private function rememberSupplierProduct(Invoice $invoice, InvoiceLine $line, array $lineData, Product $product): void
    {
        if ($invoice->getDirection() !== InvoiceDirection::INCOMING || empty($lineData['productId'])) {
            return;
        }
        $supplier = $invoice->getSupplier();
        $company = $invoice->getCompany();
        if (!$supplier || !$company) {
            return;
        }
        $ids = [
            'barcode' => $line->getStandardItemIdentification(),
            'sellerCode' => $line->getProductCode(),
            'buyerCode' => $line->getBuyerItemIdentification(),
        ];
        $this->supplierProductMatcher->learn($company, $supplier, $product, $ids, $line->getDescription(), true);
    }

    private function findOrCreateProductFromLine(Company $company, Invoice $invoice, InvoiceLine $line): Product
    {
        $productLine = ProductLine::fromUbl((string) $line->getDescription(), $line->getUnitOfMeasure(), $line->getUblExtensions(), $invoice->getUblExtensions(), code: $line->getProductCode(), incoming: $invoice->getDirection() === InvoiceDirection::INCOMING);

        return $this->productMatcher->resolve($company, $productLine, static function (Product $product) use ($line): void {
            $product->setDefaultPrice($line->getUnitPrice());
            $product->setVatRate($line->getVatRate());
            $product->setVatCategoryCode($line->getVatCategoryCode());
            if ($line->getProductCode()) {
                $product->setCode($line->getProductCode());
            }
            $product->setSource('api');
        })->product;
    }

    private function recalculateTotals(Invoice $invoice): void
    {
        $this->recalculateStoredTotals($invoice);
    }

    /**
     * Enforce the plan's monthly outgoing-invoice quota for the company's organization.
     * Called from every path that persists a new outgoing invoice (manual create,
     * proforma/receipt/delivery-note conversion, recurring issuance, storno, Stripe app)
     * so the limit cannot be bypassed by going around InvoiceController.
     *
     * @throws \DomainException when the organization has reached its monthly limit
     */
    public function assertMonthlyInvoiceLimit(?Company $company): void
    {
        $organization = $company?->getOrganization();
        if (!$organization) {
            return;
        }

        $maxPerMonth = (int) ($this->licenseManager->getFeatures($organization)['maxInvoicesPerMonth'] ?? 0);
        if ($maxPerMonth <= 0) {
            return; // 0 = unlimited
        }

        if ($this->countOutgoingInvoicesThisMonth($organization) >= $maxPerMonth) {
            throw new \DomainException('Monthly invoice limit reached for your plan.');
        }
    }

    /**
     * Organization-wide equivalent of InvoiceRepository::countThisMonth():
     * outgoing invoices created this month across all of the organization's companies.
     */
    protected function countOutgoingInvoicesThisMonth(Organization $organization): int
    {
        $firstOfMonth = new \DateTimeImmutable('first day of this month midnight');

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(Invoice::class, 'i')
            ->join('i.company', 'c')
            ->where('c.organization = :organization')
            ->andWhere('i.direction = :direction')
            ->andWhere('i.createdAt >= :since')
            ->setParameter('organization', $organization)
            ->setParameter('direction', InvoiceDirection::OUTGOING)
            ->setParameter('since', $firstOfMonth)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Compute the SPV submission time within the 00:00-06:00 upload window (Romania time).
     */
    private function computeSpvSubmissionTime(int $delayHours): \DateTimeImmutable
    {
        $tz = new \DateTimeZone('Europe/Bucharest');
        $now = new \DateTimeImmutable('now', $tz);

        if ($delayHours >= 24) {
            // Day-based delays (24, 48, 72, 96h): schedule at midnight N days from now
            $days = intdiv($delayHours, 24);
            return $now->modify(sprintf('+%d days', $days))->setTime(0, 0, 0);
        }

        // Hour-based delay (e.g. 2h): add hours, then find next 00:00-06:00 window
        $earliest = $now->modify(sprintf('+%d hours', $delayHours));
        $hour = (int) $earliest->format('H');

        if ($hour < 6) {
            return $earliest; // already in 00:00-05:59 window
        }

        // next window: midnight tomorrow (Romania time)
        return $earliest->modify('+1 day')->setTime(0, 0, 0);
    }
}
