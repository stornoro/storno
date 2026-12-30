<?php

namespace App\Controller\Api\V1;

use App\Http\SafeError;
use App\Entity\DocumentEvent;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Enum\DocumentStatus;
use App\Enum\EmailStatus;
use App\Enum\MessageKey;
use App\Exception\EmailSendBlockedException;
use App\Manager\InvoiceManager;
use App\Message\GeneratePdfMessage;
use App\Message\GenerateZipExportMessage;
use App\Enum\InvoiceDirection;
use App\Repository\CompanyRepository;
use App\Repository\EmailLogRepository;
use App\Repository\EmailTemplateRepository;
use App\Repository\InvoiceRepository;
use App\Repository\PaymentRepository;
use App\Repository\WebhookDeliveryRepository;
use App\Security\OrganizationContext;
use App\Security\Permission;
use App\Service\Export\CsvExportService;
use App\Service\Export\SagaXmlExportService;
use App\Service\Export\ZipExportService;
use App\Service\Insights\InvoiceListSummaryService;
use App\Service\Anaf\EFacturaXmlParser;
use App\Service\Anaf\UblValidator;
use App\Service\InvoiceXmlResolver;
use App\Service\InvoiceEmailService;
use App\Service\InvoiceShareService;
use App\Service\Centrifugo\CentrifugoService;
use App\Service\PaymentService;
use App\Service\DocumentEmailQueue;
use App\Service\DocumentPdfService;
use App\Service\PdfGeneratorService;
use App\Service\LicenseManager;
use App\Service\SignatureVerifierService;
use App\Constants\Pagination;
use App\Repository\InvoiceShareTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1')]
class InvoiceController extends AbstractController
{
    /** Most invoices one bulk email request may name. */
    public const BULK_EMAIL_MAX = 500;

    public function __construct(
        private readonly InvoiceManager $invoiceManager,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly OrganizationContext $organizationContext,
        private readonly CompanyRepository $companyRepository,
        private readonly PdfGeneratorService $pdfGenerator,
        private readonly DocumentPdfService $documentPdfService,
        private readonly SignatureVerifierService $signatureVerifier,
        private readonly EntityManagerInterface $entityManager,
        private readonly LicenseManager $licenseManager,
        private readonly MessageBusInterface $messageBus,
        private readonly FilesystemOperator $defaultStorage,
        private readonly CsvExportService $csvExportService,
        private readonly SagaXmlExportService $sagaXmlExportService,
        private readonly ZipExportService $zipExportService,
        private readonly InvoiceEmailService $invoiceEmailService,
        private readonly CentrifugoService $centrifugo,
        private readonly UblValidator $ublValidator,
        private readonly InvoiceXmlResolver $xmlResolver,
        private readonly PaymentService $paymentService,
        private readonly EmailTemplateRepository $emailTemplateRepository,
        private readonly EmailLogRepository $emailLogRepository,
        private readonly InvoiceShareService $shareService,
        private readonly InvoiceShareTokenRepository $shareTokenRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly LoggerInterface $logger,
        private readonly EFacturaXmlParser $xmlParser,
        private readonly WebhookDeliveryRepository $webhookDeliveryRepository,
        private readonly \App\Service\Partner\PartnerRulesService $partnerRules,
    ) {}

    #[Route('/invoices', methods: ['GET'])]
    public function index(Request $request, InvoiceListSummaryService $listSummary): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $filters = $this->normalizeDateFilters($request->query->all());
        foreach (['paymentState' => InvoiceListSummaryService::PAYMENT_STATES, 'efacturaState' => InvoiceListSummaryService::EFACTURA_STATES] as $key => $allowed) {
            if (isset($filters[$key]) && $filters[$key] !== '' && !in_array($filters[$key], $allowed, true)) {
                return $this->json(['error' => sprintf('Field "%s" must be one of: %s.', $key, implode(', ', $allowed))], Response::HTTP_BAD_REQUEST);
            }
        }
        $page = $request->query->getInt('page', 1);
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));

        $result = $this->invoiceManager->listByCompany($company, $filters, $page, $limit);

        // Asked for by the list page only, so other clients do not pay for the extra queries.
        if ($request->query->getBoolean('withSummary')) {
            $direction = in_array($filters['direction'] ?? null, ['outgoing', 'incoming'], true) ? $filters['direction'] : null;
            [$from, $to] = $this->exportDateRange($request);
            $result['summary'] = $listSummary->summary($company, $direction, $from, $to);
            $result['counts'] = $listSummary->counts($company, $direction, $from, $to);
            $result['efacturaStates'] = $listSummary->efacturaStates($result['data']);
        }

        return $this->json($result, context: ['groups' => ['invoice:list']]);
    }

    #[Route('/invoices/bulk-delete', methods: ['POST'])]
    public function bulkDelete(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        $deleted = 0;
        $errors = [];
        $companyId = null;

        foreach ($ids as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }
            try {
                $companyId ??= $invoice->getCompany()?->getId()?->toRfc4122();
                $this->denyAccessUnlessGranted('INVOICE_DELETE', $invoice);
                $this->invoiceManager->delete($invoice);
                $deleted++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        if ($deleted > 0 && $companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json(['deleted' => $deleted, 'errors' => $errors]);
    }

    #[Route('/invoices/bulk-finalize', methods: ['POST'])]
    public function bulkFinalize(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $issued = 0;
        $errors = [];
        $companyId = null;

        foreach ($ids as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }
            try {
                $companyId ??= $invoice->getCompany()?->getId()?->toRfc4122();
                $this->denyAccessUnlessGranted('INVOICE_ISSUE', $invoice);

                $validationResult = $this->ublValidator->validateFull($invoice);
                if (!$validationResult->isValid) {
                    $firstError = $validationResult->errors[0]->message ?? 'Validation failed';
                    $errors[] = ['id' => $id, 'error' => $firstError];
                    continue;
                }

                $this->invoiceManager->issue($invoice, $user);
                $this->generateAndStoreFiles($invoice);
                $issued++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        if ($issued > 0 && $companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json(['issued' => $issued, 'errors' => $errors]);
    }

    #[Route('/invoices/bulk-cancel', methods: ['POST'])]
    public function bulkCancel(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];
        $reason = $data['reason'] ?? null;

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $cancelled = 0;
        $errors = [];
        $companyId = null;

        foreach ($ids as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }
            try {
                $companyId ??= $invoice->getCompany()?->getId()?->toRfc4122();
                $this->denyAccessUnlessGranted('INVOICE_CANCEL', $invoice);
                $this->invoiceManager->cancel($invoice, $reason, $user);
                $cancelled++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        if ($cancelled > 0 && $companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json(['cancelled' => $cancelled, 'errors' => $errors]);
    }

    #[Route('/invoices/bulk-storno', methods: ['POST'])]
    public function bulkStorno(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $eligibleStatuses = [
            DocumentStatus::ISSUED,
            DocumentStatus::SENT_TO_PROVIDER,
            DocumentStatus::VALIDATED,
            DocumentStatus::SYNCED,
        ];

        $created = 0;
        $errors = [];
        $companyId = null;

        foreach ($ids as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }

            try {
                $companyId ??= $invoice->getCompany()?->getId()?->toRfc4122();
                $this->denyAccessUnlessGranted('INVOICE_REFUND', $invoice);

                // Must be outgoing
                if ($invoice->getDirection() !== InvoiceDirection::OUTGOING) {
                    throw new \DomainException('Only outgoing invoices can be refunded.');
                }

                // Status must be eligible
                if (!in_array($invoice->getStatus(), $eligibleStatuses, true)) {
                    throw new \DomainException(sprintf(
                        'Invoice status "%s" is not eligible for storno.',
                        $invoice->getStatus()->value,
                    ));
                }

                // Must not be cancelled
                if ($invoice->getCancelledAt() !== null) {
                    throw new \DomainException('Cancelled invoices cannot be refunded.');
                }

                // Must not itself be a refund (has a parent)
                if ($invoice->getParentDocument() !== null) {
                    throw new \DomainException('Refund invoices cannot be refunded.');
                }

                // Must not already have refund children
                $refundChildren = $this->invoiceRepository->findRefundChildren($invoice);
                if (!empty($refundChildren)) {
                    throw new \DomainException('Invoice already has a storno refund.');
                }

                $this->invoiceManager->assertMonthlyInvoiceLimit($invoice->getCompany());

                // Build the storno invoice
                $storno = new Invoice();
                $storno->setCompany($invoice->getCompany());
                $storno->setClient($invoice->getClient());
                $storno->setCurrency($invoice->getCurrency());
                $storno->setExchangeRate($invoice->getExchangeRate());
                $storno->setSenderName($invoice->getSenderName());
                $storno->setSenderCif($invoice->getSenderCif());

                // Use buyerSnapshot as the source of truth for buyer identity.
                // If the parent invoice doesn't have a snapshot, parse it from the stored XML on-the-fly.
                $parentSnapshot = $invoice->getBuyerSnapshot();
                if (!$parentSnapshot) {
                    $parentSnapshot = $this->buildBuyerSnapshotFromXml($invoice);
                    if ($parentSnapshot) {
                        // Also persist the snapshot back to the parent invoice for future use
                        $invoice->setBuyerSnapshot($parentSnapshot);
                    }
                }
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

                // Copy options
                $storno->setTvaLaIncasare($invoice->isTvaLaIncasare());
                $storno->setPlatitorTva($invoice->isPlatitorTva());
                $storno->setPlataOnline($invoice->isPlataOnline());

                // Copy e-Factura BT fields
                $storno->setOrderNumber($invoice->getOrderNumber());
                $storno->setContractNumber($invoice->getContractNumber());
                $storno->setBuyerReference($invoice->getBuyerReference());
                $storno->setBusinessProcessType($invoice->getBusinessProcessType());
                $storno->setPayeeName($invoice->getPayeeName());
                $storno->setPayeeIdentifier($invoice->getPayeeIdentifier());
                $storno->setPayeeLegalRegistrationIdentifier($invoice->getPayeeLegalRegistrationIdentifier());

                // Copy non-financial ublExtensions (invoicePeriod, delivery only; omit allowanceCharges, prepaidAmount)
                $origExtensions = $invoice->getUblExtensions();
                if ($origExtensions) {
                    $stornoExtensions = [];
                    if (!empty($origExtensions['invoicePeriod'])) {
                        $stornoExtensions['invoicePeriod'] = $origExtensions['invoicePeriod'];
                    }
                    if (!empty($origExtensions['delivery'])) {
                        $stornoExtensions['delivery'] = $origExtensions['delivery'];
                    }
                    if (!empty($origExtensions['additionalDocumentReferences'])) {
                        $stornoExtensions['additionalDocumentReferences'] = $origExtensions['additionalDocumentReferences'];
                    }
                    if ($stornoExtensions) {
                        $storno->setUblExtensions($stornoExtensions);
                    }
                }

                // Assign a temporary draft number
                $storno->setNumber('DRAFT-' . substr(Uuid::v7()->toRfc4122(), 0, 8));

                // Copy lines with negated quantities
                $position = 1;
                foreach ($invoice->getLines() as $originalLine) {
                    $stornoLine = new InvoiceLine();
                    $stornoLine->setPosition($position++);
                    $stornoLine->setDescription($originalLine->getDescription() ?? '');
                    $negatedQty = bcmul($originalLine->getQuantity(), '-1', 4);
                    $stornoLine->setQuantity($negatedQty);
                    $stornoLine->setUnitOfMeasure($originalLine->getUnitOfMeasure());
                    $stornoLine->setUnitPrice($originalLine->getUnitPrice());
                    $stornoLine->setVatRate($originalLine->getVatRate());
                    $stornoLine->setVatCategoryCode($originalLine->getVatCategoryCode());
                    $stornoLine->setDiscount($originalLine->getDiscount());
                    $stornoLine->setDiscountPercent($originalLine->getDiscountPercent());
                    $stornoLine->setVatIncluded($originalLine->isVatIncluded());
                    $stornoLine->setProductCode($originalLine->getProductCode());

                    // Recalculate line totals for negated quantity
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

                // Recalculate invoice totals from lines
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

                // Add DRAFT document event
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

                $created++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        if ($created > 0 && $companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json(['created' => $created, 'errors' => $errors]);
    }

    #[Route('/invoices/bulk-mark-paid', methods: ['POST'])]
    public function bulkMarkPaid(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $paymentMethod = $data['paymentMethod'] ?? 'bank_transfer';
        $paidAt = $data['paidAt'] ?? null;

        if (!$this->organizationContext->hasPermission(Permission::PAYMENT_CREATE)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $marked = 0;
        $errors = [];
        $companyId = null;

        foreach ($ids as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }
            try {
                $companyId ??= $invoice->getCompany()?->getId()?->toRfc4122();
                $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

                $balance = $invoice->getBalance();
                if (bccomp($balance, '0', 2) === 0) {
                    $errors[] = ['id' => $id, 'error' => 'Invoice is already fully paid.'];
                    continue;
                }

                if (bccomp($balance, '0', 2) < 0) {
                    // Negative invoice (storno/credit note) — mark as settled directly
                    $invoice->setAmountPaid($invoice->getTotal());
                    $invoice->setPaidAt(new \DateTimeImmutable($paidAt ?? 'now'));
                    $invoice->setPaymentMethod($paymentMethod);

                    $event = new DocumentEvent();
                    $event->setNewStatus($invoice->getStatus());
                    $event->setCreatedBy($user);
                    $event->setMetadata([
                        'action' => 'payment_recorded',
                        'amount' => $invoice->getTotal(),
                        'paymentMethod' => $paymentMethod,
                        'amountPaid' => $invoice->getAmountPaid(),
                        'balance' => $invoice->getBalance(),
                    ]);
                    $invoice->addEvent($event);

                    $this->entityManager->flush();
                } else {
                    $this->paymentService->recordPayment($invoice, [
                        'amount' => $balance,
                        'paymentMethod' => $paymentMethod,
                        'paymentDate' => $paidAt,
                    ], $user);
                }

                $marked++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        if ($marked > 0 && $companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json(['marked' => $marked, 'errors' => $errors]);
    }

    #[Route('/invoices/bulk-mark-unpaid', methods: ['POST'])]
    public function bulkMarkUnpaid(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->organizationContext->hasPermission(Permission::PAYMENT_DELETE)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $unmarked = 0;
        $errors = [];
        $companyId = null;

        foreach ($ids as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }
            try {
                $companyId ??= $invoice->getCompany()?->getId()?->toRfc4122();
                $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

                if (!$invoice->getPaidAt() && bccomp($invoice->getAmountPaid(), '0', 2) === 0) {
                    $errors[] = ['id' => $id, 'error' => 'Invoice has no payments.'];
                    continue;
                }

                $this->paymentService->deleteAllPayments($invoice, $user);
                $unmarked++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        if ($unmarked > 0 && $companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json(['unmarked' => $unmarked, 'errors' => $errors]);
    }

    /**
     * Marks one invoice as paid in full, or removes its payments. The mobile app has called
     * this route since its first release; it is the single-invoice form of the two bulk
     * actions above.
     */
    #[Route('/invoices/{uuid}/payment', methods: ['PATCH'])]
    public function setPaid(string $uuid, Request $request): JsonResponse
    {
        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !is_bool($data['paid'] ?? null)) {
            return $this->json(['error' => 'Field "paid" is required and must be true or false.'], Response::HTTP_BAD_REQUEST);
        }
        $paid = $data['paid'];

        if (!$this->organizationContext->hasPermission($paid ? Permission::PAYMENT_CREATE : Permission::PAYMENT_DELETE)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $paidAt = $data['paidAt'] ?? null;
        if ($paidAt !== null && (!is_string($paidAt) || strtotime($paidAt) === false)) {
            return $this->json(['error' => 'Field "paidAt" must be a date.'], Response::HTTP_BAD_REQUEST);
        }
        $paymentMethod = is_string($data['paymentMethod'] ?? null) && $data['paymentMethod'] !== '' ? $data['paymentMethod'] : 'bank_transfer';
        // The app sends "transfer" for a bank transfer.
        if ($paymentMethod === 'transfer') {
            $paymentMethod = 'bank_transfer';
        }

        try {
            $balance = $invoice->getBalance();
            if ($paid && bccomp($balance, '0', 2) > 0) {
                $this->paymentService->recordPayment($invoice, [
                    'amount' => $balance,
                    'paymentMethod' => $paymentMethod,
                    'paymentDate' => $paidAt,
                ], $user);
            } elseif ($paid && bccomp($balance, '0', 2) < 0) {
                // Negative invoice (storno/credit note): settled directly, as in the bulk action.
                $invoice->setAmountPaid($invoice->getTotal());
                $invoice->setPaidAt(new \DateTimeImmutable($paidAt ?? 'now'));
                $invoice->setPaymentMethod($paymentMethod);

                $event = new DocumentEvent();
                $event->setNewStatus($invoice->getStatus());
                $event->setCreatedBy($user);
                $event->setMetadata([
                    'action' => 'payment_recorded',
                    'amount' => $invoice->getTotal(),
                    'paymentMethod' => $paymentMethod,
                    'amountPaid' => $invoice->getAmountPaid(),
                    'balance' => $invoice->getBalance(),
                ]);
                $invoice->addEvent($event);

                $this->entityManager->flush();
            } elseif (!$paid && ($invoice->getPaidAt() || bccomp($invoice->getAmountPaid(), '0', 2) !== 0)) {
                $this->paymentService->deleteAllPayments($invoice, $user);
            }
            // Already in the requested state: answered with the invoice as it is.
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $companyId = $invoice->getCompany()?->getId()?->toRfc4122();
        if ($companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.bulk_updated',
            ]);
        }

        return $this->json($invoice, context: ['groups' => ['invoice:detail']]);
    }

    #[Route('/invoices/{uuid}', methods: ['GET'])]
    public function show(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $response = $this->json($invoice, context: ['groups' => ['invoice:detail']]);

        // Include refund children for refunded invoices
        $refundChildren = $this->invoiceRepository->findRefundChildren($invoice);
        if ($refundChildren) {
            $data = json_decode($response->getContent(), true);
            $data['refundInvoices'] = $refundChildren;
            $response->setContent(json_encode($data));
        }

        return $response;
    }

    #[Route('/invoices', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_CREATE)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        // Enforce monthly invoice limit
        $org = $company->getOrganization();
        $maxPerMonth = $this->licenseManager->getMaxInvoicesPerMonth($org);
        if ($maxPerMonth > 0) {
            $thisMonthCount = $this->invoiceRepository->countThisMonth($company);
            if ($thisMonthCount >= $maxPerMonth) {
                return $this->json([
                    'error' => 'Monthly invoice limit reached.',
                    'code' => 'PLAN_LIMIT',
                    'limit' => $maxPerMonth,
                ], Response::HTTP_PAYMENT_REQUIRED);
            }
        }

        $data = json_decode($request->getContent(), true);

        // Basic validation
        if (empty($data['lines']) || !is_array($data['lines'])) {
            $this->logger->warning('Invoice create: input validation failed', [
                'error' => 'At least one line is required.',
                'companyId' => (string) $company->getId(),
                'userId' => (string) $user->getId(),
            ]);
            return $this->json(['error' => 'At least one line is required.'], Response::HTTP_BAD_REQUEST);
        }

        foreach ($data['lines'] as $i => $line) {
            if (empty($line['description'])) {
                $this->logger->warning('Invoice create: input validation failed', [
                    'error' => "Line $i: description is required.",
                    'companyId' => (string) $company->getId(),
                    'userId' => (string) $user->getId(),
                ]);
                return $this->json(['error' => "Line $i: description is required."], Response::HTTP_BAD_REQUEST);
            }
            $qty = (float) ($line['quantity'] ?? 0);
            if ($qty == 0) {
                $this->logger->warning('Invoice create: input validation failed', [
                    'error' => "Line $i: quantity must be non-zero.",
                    'companyId' => (string) $company->getId(),
                    'userId' => (string) $user->getId(),
                ]);
                return $this->json(['error' => "Line $i: quantity must be non-zero."], Response::HTTP_BAD_REQUEST);
            }
            if (!isset($line['unitPrice']) || (float) $line['unitPrice'] < 0) {
                $this->logger->warning('Invoice create: input validation failed', [
                    'error' => "Line $i: unitPrice must be non-negative.",
                    'companyId' => (string) $company->getId(),
                    'userId' => (string) $user->getId(),
                ]);
                return $this->json(['error' => "Line $i: unitPrice must be non-negative."], Response::HTTP_BAD_REQUEST);
            }
        }

        try {
            $invoice = $this->invoiceManager->create($company, $data, $user);
        } catch (\Throwable $e) {
            $this->logger->error('Invoice create failed', [
                'error' => SafeError::message($e),
                'companyId' => (string) $company->getId(),
                'userId' => (string) $user->getId(),
                'trace' => $e->getTraceAsString(),
            ]);
            return $this->json(['error' => SafeError::message($e)], Response::HTTP_BAD_REQUEST);
        }

        // Inline payment on create (collect parameter). create() returns the existing invoice on
        // a retry (same idempotency key), so collect runs only while nothing has been paid: a
        // retry after a lost response does not record the payment twice, and a retry after a
        // failed payment still records it.
        if (!empty($data['collect']) && bccomp((string) ($invoice->getAmountPaid() ?: '0'), '0', 2) === 0) {
            try {
                $this->paymentService->recordPayment($invoice, [
                    'amount' => $data['collect']['value'] ?? $invoice->getTotal(),
                    'paymentMethod' => $data['collect']['type'] ?? $invoice->getPaymentMethod() ?? 'bank_transfer',
                    'paymentDate' => $data['collect']['issueDate'] ?? null,
                    'reference' => $data['collect']['documentNumber'] ?? null,
                    'notes' => $data['collect']['mentions'] ?? null,
                ], $user);
            } catch (\DomainException $e) {
                // Don't fail the entire create for a payment error — invoice was already saved
            }
        }

        $this->notifyInvoiceChange($invoice, 'invoice.created');

        // Run full validation and include results in response
        $validation = $this->ublValidator->validateFull($invoice);

        return $this->json([
            'invoice' => $invoice,
            'validation' => [
                'valid' => $validation->isValid,
                'errors' => array_map(fn ($e) => $e->toArray(), $validation->errors),
                'warnings' => $validation->warnings,
                'schematronAvailable' => $this->ublValidator->isSchematronAvailable(),
            ],
        ], Response::HTTP_CREATED, [], ['groups' => ['invoice:detail']]);
    }

    #[Route('/invoices/{uuid}', methods: ['PUT'])]
    public function update(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_EDIT', $invoice);

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);

        try {
            $invoice = $this->invoiceManager->update($invoice, $data, $user);
        } catch (\DomainException $e) {
            $this->logger->warning('Invoice update rejected: {error}', [
                'error' => $e->getMessage(),
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'userId' => (string) $user->getId(),
            ]);
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->notifyInvoiceChange($invoice, 'invoice.updated');

        // Run full validation and include results in response
        $validation = $this->ublValidator->validateFull($invoice);

        return $this->json([
            'invoice' => $invoice,
            'validation' => [
                'valid' => $validation->isValid,
                'errors' => array_map(fn ($e) => $e->toArray(), $validation->errors),
                'warnings' => $validation->warnings,
                'schematronAvailable' => $this->ublValidator->isSchematronAvailable(),
            ],
        ], context: ['groups' => ['invoice:detail']]);
    }

    #[Route('/invoices/{uuid}', methods: ['DELETE'])]
    public function deleteInvoice(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_DELETE', $invoice);

        // Capture company ID before deletion (entity will be gone after delete)
        $company = $invoice->getCompany();
        $companyId = $company?->getId()?->toRfc4122();

        try {
            $this->invoiceManager->delete($invoice);
        } catch (\DomainException $e) {
            $this->logger->warning('Invoice delete rejected: {error}', [
                'error' => $e->getMessage(),
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'status' => $invoice->getStatus()->value,
            ]);
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($companyId) {
            $this->centrifugo->queue('invoices:company_' . $companyId, [
                'type' => 'invoice.deleted',
            ]);
        }

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/invoices/{uuid}/issue', methods: ['POST'])]
    public function issue(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_ISSUE', $invoice);

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        // Validate before issuing (UblValidator logs failures internally)
        $validationResult = $this->ublValidator->validateFull($invoice);
        if (!$validationResult->isValid) {
            return $this->json([
                'error' => 'Factura contine erori de validare.',
                'valid' => false,
                'errors' => array_map(fn($e) => [
                    'message' => $e->message,
                    'source' => $e->source,
                    'ruleId' => $e->ruleId ?? null,
                    'location' => $e->location ?? null,
                ], $validationResult->errors),
                'warnings' => $validationResult->warnings,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Partner rule: credit limit — a warning in the response, never a refusal
        $creditWarning = null;
        try {
            $creditWarning = $this->partnerRules->creditLimitWarning($invoice);
        } catch (\Throwable $e) {
            $this->logger->warning('Credit limit check failed: {error}', ['error' => $e->getMessage(), 'invoiceId' => (string) $invoice->getId()]);
        }

        try {
            $this->invoiceManager->issue($invoice, $user);
        } catch (\DomainException $e) {
            $this->logger->warning('Invoice issue rejected: {error}', [
                'error' => $e->getMessage(),
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'userId' => (string) $user->getId(),
            ]);
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Generate and store XML + PDF immediately after issuing
        $this->generateAndStoreFiles($invoice);

        $this->notifyInvoiceChange($invoice, 'invoice.issued');

        return $this->json([
            'status' => $invoice->getStatus()->value,
            'number' => $invoice->getNumber(),
            'efacturaDelayHours' => $invoice->getCompany()?->getEfacturaDelayHours(),
            'scheduledSendAt' => $invoice->getScheduledSendAt()?->format('c'),
            'warning' => $creditWarning,
        ]);
    }

    #[Route('/invoices/{uuid}/submit', methods: ['POST'])]
    public function submit(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_ISSUE', $invoice);

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->invoiceManager->submitToAnaf($invoice, $user);
        } catch (\DomainException $e) {
            $this->logger->warning('Invoice submit rejected: {error}', [
                'error' => $e->getMessage(),
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'status' => $invoice->getStatus()->value,
                'userId' => (string) $user->getId(),
            ]);
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->notifyInvoiceChange($invoice, 'invoice.submitted');

        return $this->json([
            'message' => 'Factura a fost trimisa la ANAF.',
            'status' => $invoice->getStatus()->value,
        ]);
    }

    #[Route('/invoices/{uuid}/validate', methods: ['POST'])]
    public function validateInvoice(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $data = json_decode($request->getContent(), true);
        $mode = $data['mode'] ?? 'quick';

        $result = $mode === 'full'
            ? $this->ublValidator->validateFull($invoice)
            : $this->ublValidator->validateQuick($invoice);

        return $this->json([
            'valid' => $result->isValid,
            'errors' => array_map(fn ($e) => $e->toArray(), $result->errors),
            'warnings' => $result->warnings,
            'schematronAvailable' => $this->ublValidator->isSchematronAvailable(),
        ]);
    }

    #[Route('/invoices/{uuid}/cancel', methods: ['POST'])]
    public function cancel(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_CANCEL', $invoice);

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        $reason = $data['reason'] ?? null;

        try {
            $this->invoiceManager->cancel($invoice, $reason, $user);
        } catch (\DomainException $e) {
            $this->logger->warning('Invoice cancel rejected: {error}', [
                'error' => $e->getMessage(),
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'status' => $invoice->getStatus()->value,
                'userId' => (string) $user->getId(),
            ]);
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->notifyInvoiceChange($invoice, 'invoice.cancelled');

        return $this->json($invoice, context: ['groups' => ['invoice:detail']]);
    }

    #[Route('/invoices/{uuid}/restore', methods: ['POST'])]
    public function restore(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_EDIT', $invoice);

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->invoiceManager->restore($invoice, $user);
        } catch (\DomainException $e) {
            $this->logger->warning('Invoice restore rejected: {error}', [
                'error' => $e->getMessage(),
                'invoiceId' => (string) $invoice->getId(),
                'invoiceNumber' => $invoice->getNumber(),
                'status' => $invoice->getStatus()->value,
                'userId' => (string) $user->getId(),
            ]);
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->notifyInvoiceChange($invoice, 'invoice.restored');

        return $this->json($invoice, context: ['groups' => ['invoice:detail']]);
    }

    /**
     * Resync a single invoice with its client's current profile data (name, CUI, VAT rules).
     * Only allowed while the invoice has not been uploaded to ANAF (or was rejected).
     */
    #[Route('/invoices/{uuid}/sync-client', methods: ['POST'])]
    public function syncClient(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_EDIT', $invoice);

        try {
            $this->invoiceManager->syncInvoiceWithClient($invoice);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->notifyInvoiceChange($invoice, 'invoice.updated');

        return $this->json($invoice, context: ['groups' => ['invoice:detail']]);
    }

    #[Route('/invoices/{uuid}/cancel-scheduled-email', methods: ['POST'])]
    public function cancelScheduledEmail(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_EDIT', $invoice);

        $invoice->setScheduledEmailAt(null);
        $this->entityManager->flush();

        return $this->json($invoice, context: ['groups' => ['invoice:detail']]);
    }

    /**
     * Turns the company's automatic overdue reminders off (or back on) for this invoice.
     * Works on issued invoices too, which the regular update refuses.
     */
    #[Route('/invoices/{uuid}/overdue-reminders', methods: ['POST'])]
    public function overdueReminders(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_EDIT', $invoice);

        $data = json_decode($request->getContent(), true) ?: [];
        if (!array_key_exists('enabled', $data) || !is_bool($data['enabled'])) {
            return $this->json(['error' => 'enabled is required and must be true or false.'], Response::HTTP_BAD_REQUEST);
        }

        $invoice->setOverdueRemindersDisabled(!$data['enabled']);
        $this->entityManager->flush();

        return $this->json($invoice, context: ['groups' => ['invoice:detail']]);
    }

    #[Route('/invoices/{uuid}/xml', methods: ['GET'])]
    public function downloadXml(string $uuid): Response
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $xml = $this->xmlResolver->resolve($invoice);
        if (!$xml) {
            return $this->json(['error' => 'Could not generate XML.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new Response($xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => sprintf('attachment; filename="invoice-%s.xml"', $invoice->getNumber()),
        ]);
    }

    #[Route('/invoices/{uuid}/anaf-response', methods: ['GET'])]
    public function downloadAnafResponse(
        string $uuid,
        \App\Service\Anaf\AnafTokenResolver $tokenResolver,
        \App\Service\Anaf\EFacturaClient $eFacturaClient,
    ): Response {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $downloadId = $invoice->getAnafDownloadId();
        if (!$downloadId) {
            return $this->json(['error' => 'No ANAF response available for this invoice.'], Response::HTTP_NOT_FOUND);
        }

        $company = $invoice->getCompany();
        $token = $tokenResolver->resolve($company);
        if (!$token) {
            return $this->json(['error' => 'No valid ANAF token. Reconnect ANAF from settings.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $content = $eFacturaClient->download($downloadId, $token);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'Failed to download from ANAF: ' . SafeError::message($e)], Response::HTTP_BAD_GATEWAY);
        }

        // ANAF returns a ZIP — detect content type
        $isZip = str_starts_with($content, "PK");
        $ext = $isZip ? 'zip' : 'xml';
        $mime = $isZip ? 'application/zip' : 'application/xml';

        return new Response($content, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => sprintf('attachment; filename="anaf-response-%s.%s"', $invoice->getNumber(), $ext),
        ]);
    }

    #[Route('/invoices/{uuid}/signature', methods: ['GET'])]
    public function downloadSignature(string $uuid): Response
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $sigPath = $invoice->getSignaturePath();
        if (!$sigPath || !$this->defaultStorage->fileExists($sigPath)) {
            return $this->json(['error' => 'Signature not available.'], Response::HTTP_NOT_FOUND);
        }

        $signature = $this->defaultStorage->read($sigPath);

        return new Response($signature, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => sprintf('attachment; filename="signature-%s.xml"', $invoice->getNumber()),
        ]);
    }

    #[Route('/invoices/{uuid}/pdf', methods: ['GET'])]
    public function downloadPdf(string $uuid): Response
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $org = $invoice->getCompany()?->getOrganization();
        if ($org && !$this->licenseManager->canGeneratePdf($org)) {
            return $this->json([
                'error' => 'PDF generation is not available on your plan.',
                'code' => 'PLAN_LIMIT',
            ], Response::HTTP_PAYMENT_REQUIRED);
        }

        // Outgoing invoices: always generate fresh via Twig templates (uses latest template settings)
        if ($this->documentPdfService->isOutgoingInvoice($invoice)) {
            try {
                $pdfContent = $this->documentPdfService->generateInvoicePdf($invoice);
            } catch (\Throwable $e) {
                $this->logger->error('PDF generation failed', ['error' => $e->getMessage()]);
                return $this->json(['error' => 'PDF generation failed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return new Response($pdfContent, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => sprintf('inline; filename="invoice-%s.pdf"', $invoice->getNumber()),
            ]);
        }

        // Incoming invoices: serve cached PDF if available
        $pdfPath = $invoice->getPdfPath();
        if ($pdfPath && $this->defaultStorage->fileExists($pdfPath)) {
            $pdfContent = $this->defaultStorage->read($pdfPath);

            return new Response($pdfContent, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => sprintf('inline; filename="invoice-%s.pdf"', $invoice->getNumber()),
            ]);
        }

        // Incoming invoices: generate PDF from XML via Java service
        $xml = $this->xmlResolver->resolve($invoice);
        if (!$xml) {
            return $this->json(['error' => 'Could not generate XML for PDF.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            $pdfContent = $this->pdfGenerator->generatePdf($xml);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => 'PDF generation failed: ' . SafeError::message($e)], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new Response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="invoice-%s.pdf"', $invoice->getNumber()),
        ]);
    }

    #[Route('/invoices/{uuid}/events', methods: ['GET'])]
    public function events(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $events = $invoice->getEvents()->map(fn ($e) => [
            'id' => (string) $e->getId(),
            'previousStatus' => $e->getPreviousStatus()?->value,
            'newStatus' => $e->getNewStatus()->value,
            'metadata' => $e->getMetadata(),
            'createdAt' => $e->getCreatedAt()->format('c'),
            'createdBy' => $e->getCreatedBy()?->getEmail(),
        ])->toArray();

        return $this->json(array_values($events));
    }

    #[Route('/invoices/{uuid}/webhook-deliveries', methods: ['GET'])]
    public function webhookDeliveries(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 20)));

        $deliveries = $this->webhookDeliveryRepository->findByInvoicePaginated($invoice, $page, $limit);
        $total = $this->webhookDeliveryRepository->countByInvoice($invoice);

        return $this->json([
            'data' => array_map(function ($d) {
                $endpoint = $d->getEndpoint();
                return [
                    'id' => $d->getId()->toRfc4122(),
                    'endpoint' => $endpoint ? [
                        'id' => $endpoint->getId()->toRfc4122(),
                        'url' => $endpoint->getUrl(),
                        'description' => $endpoint->getDescription(),
                    ] : null,
                    'eventType' => $d->getEventType(),
                    'status' => $d->getStatus()->value,
                    'responseStatusCode' => $d->getResponseStatusCode(),
                    'durationMs' => $d->getDurationMs(),
                    'attempt' => $d->getAttempt(),
                    'errorMessage' => $d->getErrorMessage(),
                    'triggeredAt' => $d->getTriggeredAt()?->format('c'),
                    'completedAt' => $d->getCompletedAt()?->format('c'),
                    'nextRetryAt' => $d->getNextRetryAt()?->format('c'),
                ];
            }, $deliveries),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
            ],
        ]);
    }

    #[Route('/invoices/{uuid}/verify-signature', methods: ['POST'])]
    public function verifySignature(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $org = $invoice->getCompany()?->getOrganization();
        if ($org && !$this->licenseManager->canVerifySignature($org)) {
            return $this->json([
                'error' => 'Verificarea semnaturii necesita plan Pro.',
                'code' => 'PLAN_LIMIT',
            ], Response::HTTP_PAYMENT_REQUIRED);
        }

        $xml = $this->xmlResolver->resolve($invoice);
        $sigPath = $invoice->getSignaturePath();
        $signature = ($sigPath && $this->defaultStorage->fileExists($sigPath))
            ? $this->defaultStorage->read($sigPath)
            : null;

        if (!$xml || !$signature) {
            return $this->json([
                'valid' => false,
                'message' => 'Semnatura indisponibila',
            ], Response::HTTP_NOT_FOUND);
        }

        $result = $this->signatureVerifier->verify($xml, $signature);

        $invoice->setSignatureValid($result['valid']);
        $this->entityManager->flush();

        return $this->json($result);
    }

    #[Route('/invoices/export/csv', methods: ['GET'])]
    public function exportCsv(
        Request $request,
        \App\Repository\Export\InvoiceExportQueries $exportQueries,
        \App\Service\Export\StreamedExportFactory $streamedExport,
        \App\Service\Export\ExportPlanGate $exportPlanGate,
    ): Response {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        $filters = $this->normalizeDateFilters($request->query->all());
        unset($filters['status']);
        $filters['excludeCancelled'] = true;
        // No limit: exports must contain every invoice in range, not a page. The rows are
        // read in batches and streamed; priming runs the first query before the response starts.
        $invoices = \App\Service\Export\StreamedExportFactory::prime($exportQueries->iterate($company, $filters));

        return $streamedExport->csv(
            sprintf('facturi-%s.csv', date('Y-m-d')),
            CsvExportService::CSV_HEADERS,
            $this->csvExportService->rows($invoices),
        );
    }

    #[Route('/invoices/export/saga-xml', methods: ['GET'])]
    public function exportSagaXml(
        Request $request,
        \App\Repository\Export\InvoiceExportQueries $exportQueries,
        \App\Service\Export\StreamedExportFactory $streamedExport,
        \App\Service\Export\ExportPlanGate $exportPlanGate,
    ): Response {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        $filters = $this->normalizeDateFilters($request->query->all());
        unset($filters['status']);
        $filters['excludeCancelled'] = true;
        // No limit: exports must contain every invoice in range, not a page. The file name
        // needs the first and last issue date before the body, so they come from an aggregate.
        $range = array_filter($exportQueries->issueDateRange($company, $filters));
        $filename = $this->buildSagaFilename('F', $range, fn (\DateTimeInterface $d) => $d);
        $invoices = \App\Service\Export\StreamedExportFactory::prime($exportQueries->iterate($company, $filters));

        return $streamedExport->xml($filename, fn () => $this->sagaXmlExportService->streamInvoicesXml($invoices, $company));
    }

    #[Route('/invoices/export/receipts-saga-xml', methods: ['GET'])]
    public function exportReceiptsSagaXml(
        Request $request,
        \App\Repository\Export\PaymentExportQueries $paymentExportQueries,
        \App\Service\Export\StreamedExportFactory $streamedExport,
        \App\Service\Export\ExportPlanGate $exportPlanGate,
    ): Response {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        [$dateFrom, $dateTo] = $this->exportDateRange($request);
        // Called with no payments, this only resolves the account map and the currency filter.
        [, $accountMap, $currencyTag] = $this->filterPaymentsByCurrency($request, $company, []);
        $prepared = $paymentExportQueries->prepare($company, InvoiceDirection::OUTGOING, $dateFrom, $dateTo, $currencyTag);
        $filename = $this->buildSagaFilename('I', array_filter([$prepared['minDate'], $prepared['maxDate']]), fn (\DateTimeInterface $d) => $d, $currencyTag);

        return $streamedExport->xml($filename, fn () => $this->sagaXmlExportService->streamReceiptsXml($paymentExportQueries->iterate($prepared['ids']), $accountMap));
    }

    #[Route('/invoices/export/payments-saga-xml', methods: ['GET'])]
    public function exportPaymentsSagaXml(
        Request $request,
        \App\Repository\Export\PaymentExportQueries $paymentExportQueries,
        \App\Service\Export\StreamedExportFactory $streamedExport,
        \App\Service\Export\ExportPlanGate $exportPlanGate,
    ): Response {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        [$dateFrom, $dateTo] = $this->exportDateRange($request);
        // Called with no payments, this only resolves the account map and the currency filter.
        [, $accountMap, $currencyTag] = $this->filterPaymentsByCurrency($request, $company, []);
        $prepared = $paymentExportQueries->prepare($company, InvoiceDirection::INCOMING, $dateFrom, $dateTo, $currencyTag);
        $filename = $this->buildSagaFilename('P', array_filter([$prepared['minDate'], $prepared['maxDate']]), fn (\DateTimeInterface $d) => $d, $currencyTag);

        return $streamedExport->xml($filename, fn () => $this->sagaXmlExportService->streamPaymentsXml($paymentExportQueries->iterate($prepared['ids']), $accountMap));
    }

    #[Route('/invoices/export/zip', methods: ['POST'])]
    public function exportZip(Request $request, \App\Service\Export\ExportPlanGate $exportPlanGate): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        $user = $this->getUser();
        if (!$user) {
            return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (empty($ids)) {
            return $this->json(['error' => 'No invoice IDs provided.'], Response::HTTP_BAD_REQUEST);
        }

        if (count($ids) > 100) {
            return $this->json(['error' => 'Maximum 100 invoices per export.'], Response::HTTP_BAD_REQUEST);
        }

        $this->messageBus->dispatch(new GenerateZipExportMessage(
            companyId: (string) $company->getId(),
            invoiceIds: $ids,
            userId: (string) $user->getId(),
        ));

        return $this->json([
            'message' => 'Export-ul este in curs de procesare.',
        ], Response::HTTP_ACCEPTED);
    }

    #[Route('/invoices/export/efactura-zip', methods: ['POST'])]
    public function exportEfacturaZip(Request $request, \App\Repository\Export\InvoiceExportQueries $exportQueries, \App\Service\Export\ExportPlanGate $exportPlanGate): Response
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        $data = json_decode($request->getContent(), true);
        $direction = $data['direction'] ?? null;
        $dateFrom = $data['dateFrom'] ?? null;
        $dateTo = $data['dateTo'] ?? null;

        if (!in_array($direction, ['outgoing', 'incoming'], true)) {
            return $this->json(['error' => 'Field "direction" must be "outgoing" or "incoming".'], Response::HTTP_BAD_REQUEST);
        }
        foreach (['dateFrom' => $dateFrom, 'dateTo' => $dateTo] as $field => $value) {
            if ($value !== null && $value !== '' && (!is_string($value) || \DateTimeImmutable::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') !== $value)) {
                return $this->json(['error' => sprintf('Field "%s" must be a date in YYYY-MM-DD format.', $field)], Response::HTTP_BAD_REQUEST);
            }
        }
        if ($dateFrom && $dateTo && $dateFrom > $dateTo) {
            return $this->json(['error' => 'dateFrom must be before or equal to dateTo.'], Response::HTTP_BAD_REQUEST);
        }

        $filters = ['direction' => $direction, 'excludeCancelled' => true];
        if ($dateFrom) {
            $filters['dateFrom'] = $dateFrom;
        }
        if ($dateTo) {
            $filters['dateTo'] = $dateTo;
        }

        // No limit: exports must contain every invoice in range, not a page. Queue versus
        // inline is decided on a COUNT, so no invoice is hydrated to count it.
        $total = $exportQueries->count($company, $filters);

        if ($total === 0) {
            return $this->json(['error' => 'No invoices found for the selected period.', 'messageKey' => MessageKey::ERR_NO_INVOICES_FOR_PERIOD], Response::HTTP_NOT_FOUND);
        }

        // For large batches, dispatch async
        if ($total > 100) {
            $user = $this->getUser();
            if (!$user) {
                return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
            }

            $ids = $exportQueries->ids($company, $filters);

            $this->messageBus->dispatch(new GenerateZipExportMessage(
                companyId: (string) $company->getId(),
                invoiceIds: $ids,
                userId: (string) $user->getId(),
            ));

            return $this->json([
                'message' => 'Export-ul este in curs de procesare. Vei primi o notificare cand este gata.',
                'count' => count($ids),
            ], Response::HTTP_ACCEPTED);
        }

        // Synchronous ZIP generation, written to a temporary file that is streamed and then deleted.
        $zipFile = $this->zipExportService->generateToFile($exportQueries->iterate($company, $filters));
        $label = $direction === 'outgoing' ? 'clienti' : 'furnizori';
        // Named after the exported period when there is one, else after today.
        $dateSuffix = $dateFrom && $dateTo ? $dateFrom . '_' . $dateTo : date('Y-m-d');

        $response = new \Symfony\Component\HttpFoundation\BinaryFileResponse($zipFile, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => sprintf('attachment; filename="efactura-%s_%s.zip"', $label, $dateSuffix),
        ], false, null, false, false);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route('/invoices/{uuid}/email', methods: ['POST'])]
    public function emailInvoice(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_SEND', $invoice);

        // Only outgoing (issued) invoices can be emailed
        if ($invoice->getDirection() !== InvoiceDirection::OUTGOING) {
            return $this->json(['error' => 'Only outgoing invoices can be sent by email.'], Response::HTTP_BAD_REQUEST);
        }

        $blockedStatuses = [DocumentStatus::DRAFT, DocumentStatus::CANCELLED];
        if (in_array($invoice->getStatus(), $blockedStatuses, true)) {
            return $this->json(['error' => 'Draft or cancelled invoices cannot be sent by email.'], Response::HTTP_BAD_REQUEST);
        }

        $org = $invoice->getCompany()?->getOrganization();
        if ($org && !$this->licenseManager->canSendEmails($org)) {
            return $this->json([
                'error' => 'Email sending is not available on your plan.',
                'code' => 'PLAN_LIMIT',
            ], Response::HTTP_PAYMENT_REQUIRED);
        }

        $data = json_decode($request->getContent(), true);
        $to = $data['to'] ?? null;

        if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => 'Valid email address required.'], Response::HTTP_BAD_REQUEST);
        }

        // Validate CC/BCC arrays
        $cc = $data['cc'] ?? null;
        $bcc = $data['bcc'] ?? null;

        if ($cc) {
            foreach ($cc as $email) {
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $this->json(['error' => 'Invalid CC email address: ' . $email], Response::HTTP_BAD_REQUEST);
                }
            }
        }

        if ($bcc) {
            foreach ($bcc as $email) {
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return $this->json(['error' => 'Invalid BCC email address: ' . $email], Response::HTTP_BAD_REQUEST);
                }
            }
        }

        // Load template if provided
        $template = null;
        $templateId = $data['templateId'] ?? null;
        if ($templateId) {
            $template = $this->emailTemplateRepository->find($templateId);
            if (!$template || !$template->getCompany()?->getId()?->equals($invoice->getCompany()?->getId())) {
                return $this->json(['error' => 'Email template not found.'], Response::HTTP_BAD_REQUEST);
            }
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();

        try {
            $emailLog = $this->invoiceEmailService->send(
                $invoice,
                $to,
                $data['subject'] ?? null,
                $data['body'] ?? null,
                $cc,
                $bcc,
                $template,
                $user,
            );
        } catch (EmailSendBlockedException $e) {
            $headers = $e->retryAfter ? ['Retry-After' => (string) $e->retryAfter] : [];

            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus, $headers);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'Failed to send email: ' . SafeError::message($e)], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json($emailLog, context: ['groups' => ['email_log:detail']]);
    }

    /**
     * Queues the email of many invoices in one call. Each invoice goes to the email of its
     * client, with the template or the default text. The emails leave in the background;
     * GET /invoices/bulk-email/{batchId} follows them.
     */
    #[Route('/invoices/bulk-email', methods: ['POST'])]
    public function bulkEmail(Request $request, DocumentEmailQueue $emailQueue): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = \is_array($data) ? ($data['ids'] ?? []) : [];

        if (!\is_array($ids) || \count($ids) === 0 || \count($ids) > self::BULK_EMAIL_MAX) {
            return $this->json(['error' => sprintf('Provide between 1 and %d IDs.', self::BULK_EMAIL_MAX)], Response::HTTP_BAD_REQUEST);
        }

        $subject = isset($data['subject']) && \is_string($data['subject']) && $data['subject'] !== '' ? $data['subject'] : null;
        $body = isset($data['body']) && \is_string($data['body']) && $data['body'] !== '' ? $data['body'] : null;
        $templateId = $data['templateId'] ?? null;
        $template = null;
        if ($templateId) {
            $template = \is_string($templateId) && Uuid::isValid($templateId) ? $this->emailTemplateRepository->find($templateId) : null;
            if (!$template) {
                return $this->json(['error' => 'Email template not found.'], Response::HTTP_BAD_REQUEST);
            }
        }

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();
        $batchId = Uuid::v7()->toRfc4122();
        $queued = 0;
        $errors = [];
        // An organization-wide block (daily cap, pause, plan) holds for the rest of the list
        $stopped = [];

        foreach (array_values(array_unique(array_map('strval', $ids))) as $id) {
            $invoice = $this->findInvoice($id);
            if (!$invoice) {
                $errors[] = ['id' => $id, 'error' => 'Invoice not found.'];
                continue;
            }

            try {
                $this->denyAccessUnlessGranted('INVOICE_SEND', $invoice);
            } catch (\Throwable) {
                $errors[] = ['id' => $id, 'error' => 'Access denied.'];
                continue;
            }

            $orgId = (string) $invoice->getCompany()?->getOrganization()?->getId();
            if (isset($stopped[$orgId])) {
                $errors[] = ['id' => $id] + $stopped[$orgId];
                continue;
            }

            if ($invoice->getDirection() !== InvoiceDirection::OUTGOING) {
                $errors[] = ['id' => $id, 'error' => 'Only outgoing invoices can be sent by email.'];
                continue;
            }
            if (\in_array($invoice->getStatus(), [DocumentStatus::DRAFT, DocumentStatus::CANCELLED], true)) {
                $errors[] = ['id' => $id, 'error' => 'Draft or cancelled invoices cannot be sent by email.'];
                continue;
            }
            if ($template && !$template->getCompany()?->getId()?->equals($invoice->getCompany()?->getId())) {
                $errors[] = ['id' => $id, 'error' => 'The email template belongs to another company.'];
                continue;
            }

            $to = $invoice->getClient()?->getEmail();
            if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $errors[] = ['id' => $id, 'error' => 'The client has no email address.', 'code' => 'EMAIL_NO_RECIPIENT'];
                continue;
            }

            try {
                $emailQueue->enqueueInvoice($invoice, $to, $subject, $body, $template, $user, $batchId);
                $queued++;
            } catch (EmailSendBlockedException $e) {
                $error = ['error' => $e->getMessage(), 'code' => $e->errorCode];
                $errors[] = ['id' => $id] + $error;
                if ($e->isOrganizationWide()) {
                    $stopped[$orgId] = $error;
                }
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        return $this->json([
            'batchId' => $queued > 0 ? $batchId : null,
            'queued' => $queued,
            'errors' => $errors,
        ], $queued > 0 ? Response::HTTP_ACCEPTED : Response::HTTP_OK);
    }

    #[Route('/invoices/bulk-email/{batchId}', methods: ['GET'], requirements: ['batchId' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    public function bulkEmailStatus(string $batchId): JsonResponse
    {
        $first = $this->emailLogRepository->findOneByBatch($batchId);
        $invoice = $first?->getInvoice();
        if (!$first || !$invoice) {
            return $this->json(['error' => 'Batch not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $counts = $this->emailLogRepository->countByBatch($batchId);
        $total = array_sum($counts);
        $queued = $counts[EmailStatus::QUEUED->value] ?? 0;

        $failures = [];
        foreach ($this->emailLogRepository->findFailedByBatch($batchId) as $log) {
            $failures[] = [
                'invoiceId' => $log->getInvoice() ? (string) $log->getInvoice()->getId() : null,
                'invoiceNumber' => $log->getInvoice()?->getNumber(),
                'to' => $log->getToEmail(),
                'status' => $log->getStatus()->value,
                'error' => $log->getErrorMessage(),
            ];
        }

        return $this->json([
            'batchId' => $batchId,
            'total' => $total,
            'queued' => $queued,
            'sent' => ($counts[EmailStatus::SENT->value] ?? 0) + ($counts[EmailStatus::DELIVERED->value] ?? 0),
            'delivered' => $counts[EmailStatus::DELIVERED->value] ?? 0,
            'bounced' => $counts[EmailStatus::BOUNCED->value] ?? 0,
            'failed' => $counts[EmailStatus::FAILED->value] ?? 0,
            'done' => $queued === 0,
            'failures' => $failures,
        ]);
    }

    #[Route('/invoices/{uuid}/email-defaults', methods: ['GET'])]
    public function emailDefaults(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $company = $invoice->getCompany();
        $defaultTemplate = $company ? $this->emailTemplateRepository->findDefaultForCompanyAndCategory($company, 'invoice') : null;

        $to = $this->invoiceEmailService->getDefaultRecipient($invoice);
        $templateId = null;
        $invoiceNumber = $invoice->getNumber() ?? 'N/A';
        $companyName = $company?->getName() ?? '';

        if ($defaultTemplate) {
            $subject = $this->invoiceEmailService->substituteVariables($defaultTemplate->getSubject(), $invoice);
            $body = $this->invoiceEmailService->substituteVariables($defaultTemplate->getBody(), $invoice);
            $templateId = (string) $defaultTemplate->getId();
        } else {
            $subject = sprintf('Factura %s - %s', $invoiceNumber, $companyName);
            $body = sprintf(
                "Buna ziua,\n\nVa trimitem atasat factura %s.\n\nCu stima,\n%s",
                $invoiceNumber,
                $companyName,
            );
        }

        return $this->json([
            'to' => $to,
            'subject' => $subject,
            'body' => $body,
            'templateId' => $templateId,
        ]);
    }

    #[Route('/invoices/{uuid}/emails', methods: ['GET'])]
    public function invoiceEmails(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $logs = $this->emailLogRepository->findByInvoice($invoice);

        return $this->json($logs, context: ['groups' => ['email_log:list', 'email_log:detail', 'email_event:list']]);
    }

    #[Route('/invoices/{uuid}/attachments/{attachmentId}', methods: ['GET'])]
    public function downloadAttachment(string $uuid, string $attachmentId): Response
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $attachment = null;
        foreach ($invoice->getAttachments() as $att) {
            if ((string) $att->getId() === $attachmentId) {
                $attachment = $att;
                break;
            }
        }

        if (!$attachment) {
            return $this->json(['error' => 'Attachment not found.'], Response::HTTP_NOT_FOUND);
        }

        $content = $attachment->getContent();

        if (!$content) {
            return $this->json(['error' => 'Attachment content not available.'], Response::HTTP_NOT_FOUND);
        }

        // Use StreamedResponse to avoid loading entire BLOB into memory
        $response = new StreamedResponse(function () use ($content) {
            if (is_resource($content)) {
                fpassthru($content);
                fclose($content);
            } else {
                echo $content;
            }
        });

        $response->headers->set('Content-Type', $attachment->getMimeType());
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="%s"', $attachment->getFilename()));
        if ($attachment->getSize()) {
            $response->headers->set('Content-Length', (string) $attachment->getSize());
        }
        // Cache for 1 hour — attachment content doesn't change
        $response->setMaxAge(3600);
        $response->setPrivate();

        return $response;
    }

    #[Route('/invoices/{uuid}/share-links', methods: ['GET'])]
    public function listShareLinks(string $uuid): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_VIEW', $invoice);

        $tokens = $this->shareTokenRepository->findByInvoice($invoice);

        $data = array_map(fn ($t) => [
            'id' => $t->getId()->toRfc4122(),
            'token' => $t->getToken(),
            'status' => $t->getStatus()->value,
            'url' => $this->shareService->getShareUrl($t),
            'paymentEnabled' => $t->isPaymentEnabled(),
            'createdAt' => $t->getCreatedAt()?->format('c'),
            'expiresAt' => $t->getExpiresAt()?->format('c'),
            'revokedAt' => $t->getRevokedAt()?->format('c'),
            'lastViewedAt' => $t->getLastViewedAt()?->format('c'),
            'viewCount' => $t->getViewCount(),
            'isValid' => $t->isValid(),
            'createdBy' => $t->getCreatedBy()?->getEmail(),
        ], $tokens);

        return $this->json($data);
    }

    #[Route('/invoices/{uuid}/share-links', methods: ['POST'])]
    public function createShareLink(string $uuid, Request $request): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_SEND', $invoice);

        /** @var \App\Entity\User|null $user */
        $user = $this->getUser();

        $data = json_decode($request->getContent(), true);
        $expiryDays = $data['expiryDays'] ?? 30;

        $token = $this->shareService->createShareToken($invoice, null, $user, (int) $expiryDays);

        return $this->json([
            'id' => $token->getId()->toRfc4122(),
            'token' => $token->getToken(),
            'url' => $this->shareService->getShareUrl($token),
            'expiresAt' => $token->getExpiresAt()?->format('c'),
        ], Response::HTTP_CREATED);
    }

    #[Route('/invoices/{uuid}/share-links/{linkId}', methods: ['DELETE'])]
    public function revokeShareLink(string $uuid, string $linkId): JsonResponse
    {
        $invoice = $this->findInvoice($uuid);
        if (!$invoice) {
            return $this->json(['error' => 'Invoice not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('INVOICE_EDIT', $invoice);

        $token = $this->shareTokenRepository->find($linkId);
        if (!$token || $token->getInvoice() !== $invoice) {
            return $this->json(['error' => 'Share link not found.'], Response::HTTP_NOT_FOUND);
        }

        $token->revoke();
        $this->entityManager->flush();

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }

    private function resolveCompany(Request $request): ?\App\Entity\Company
    {
        return $this->organizationContext->resolveCompany($request);
    }

    /**
     * Build the SAGA import XML filename: {prefix}_{start}_{end}[_{currency}].xml
     * (e.g. i_01-01-2026_31-01-2026_RON.xml). The prefix is lowercased and dates
     * are dd-mm-yyyy. Start/end are the min/max of the given date on the exported
     * set; if the set is empty, both fall back to today.
     */
    /**
     * Build the SAGA cash/bank/card account map: company stored settings,
     * overridden by per-request query params (`accountCash`, `accountBank`,
     * `accountCard`) so the caller can pick the right analytic at export time.
     *
     * @return array{cash?: string, bank_transfer?: string, card?: string}
     */
    private function resolveSagaAccountMap(Request $request, \App\Entity\Company $company, ?string $currency = null): array
    {
        $settings = $company->getExportSettingsWithDefaults();
        $saga = $settings['saga'] ?? [];

        $cash = $saga['accountCash'] ?? '';
        $bank = $saga['accountBank'] ?? '';
        $card = $saga['accountCard'] ?? '';

        if ($currency !== null && strtoupper($currency) !== 'RON') {
            $overrides = is_array($saga['currencyAccounts'] ?? null) ? $saga['currencyAccounts'] : [];
            $perCurrency = is_array($overrides[strtoupper($currency)] ?? null) ? $overrides[strtoupper($currency)] : [];
            $cash = $perCurrency['cash'] ?? $cash;
            $bank = $perCurrency['bank'] ?? $bank;
            $card = $perCurrency['card'] ?? $card;
        }

        $pairs = [
            'cash' => trim((string) $request->query->get('accountCash', $cash)),
            'bank_transfer' => trim((string) $request->query->get('accountBank', $bank)),
            'card' => trim((string) $request->query->get('accountCard', $card)),
        ];

        return array_filter($pairs, static fn ($v) => $v !== '');
    }

    /**
     * @param \App\Entity\Payment[] $payments
     * @return array{0: \App\Entity\Payment[], 1: array<string,string>, 2: ?string}
     */
    /**
     * The list and export filters are keyed dateFrom/dateTo; `from`/`to` are accepted as
     * aliases so a caller using the short names still gets a filtered result instead of
     * the whole history.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function normalizeDateFilters(array $filters): array
    {
        foreach (['from' => 'dateFrom', 'to' => 'dateTo'] as $alias => $key) {
            if (!isset($filters[$key]) && isset($filters[$alias]) && is_string($filters[$alias]) && $filters[$alias] !== '') {
                $filters[$key] = $filters[$alias];
            }
            unset($filters[$alias]);
        }

        return $filters;
    }

    /**
     * @return array{0: ?string, 1: ?string} [dateFrom, dateTo] as YYYY-MM-DD, or null when absent or malformed
     */
    private function exportDateRange(Request $request): array
    {
        $filters = $this->normalizeDateFilters($request->query->all());
        $parse = static function (mixed $value): ?string {
            if (!is_string($value) || $value === '') {
                return null;
            }
            try {
                return (new \DateTimeImmutable($value))->format('Y-m-d');
            } catch (\Exception) {
                return null;
            }
        };

        return [$parse($filters['dateFrom'] ?? null), $parse($filters['dateTo'] ?? null)];
    }

    private function filterPaymentsByCurrency(Request $request, \App\Entity\Company $company, array $payments): array
    {
        $requested = $request->query->get('currency');
        $currency = $requested !== null ? strtoupper(trim((string) $requested)) : null;

        if ($currency !== null && $currency !== '') {
            $filtered = array_values(array_filter(
                $payments,
                static fn (\App\Entity\Payment $p) => strtoupper($p->getCurrency() ?: 'RON') === $currency,
            ));
            return [$filtered, $this->resolveSagaAccountMap($request, $company, $currency), $currency];
        }

        return [$payments, $this->resolveSagaAccountMap($request, $company), null];
    }

    private function buildSagaFilename(string $prefix, array $docs, callable $dateExtractor, ?string $currencyTag = null): string
    {
        $start = null;
        $end = null;
        foreach ($docs as $doc) {
            $d = $dateExtractor($doc);
            if (!$d instanceof \DateTimeInterface) {
                continue;
            }
            if ($start === null || $d < $start) {
                $start = $d;
            }
            if ($end === null || $d > $end) {
                $end = $d;
            }
        }

        $fallback = new \DateTimeImmutable('today');
        $start ??= $fallback;
        $end ??= $fallback;

        $suffix = $currencyTag !== null && $currencyTag !== '' ? '_' . $currencyTag : '';

        return sprintf(
            '%s_%s_%s%s.xml',
            strtolower($prefix),
            $start->format('d-m-Y'),
            $end->format('d-m-Y'),
            $suffix,
        );
    }

    private function findInvoice(string $uuid): ?Invoice
    {
        return $this->invoiceRepository->findWithDetails($uuid);
    }

    private function generateAndStoreFiles(Invoice $invoice): void
    {
        try {
            $xml = $this->xmlResolver->resolve($invoice);
            if (!$xml) {
                return;
            }

            $cif = (string) $invoice->getCompany()?->getCif();
            $issueDate = $invoice->getIssueDate();
            $basePath = sprintf(
                '%s/%s/%s/%s',
                $cif,
                $issueDate?->format('Y') ?? date('Y'),
                $issueDate?->format('m') ?? date('m'),
                $invoice->getId()
            );

            // Store XML
            if (!$invoice->getXmlPath()) {
                $xmlPath = $basePath . '.xml';
                $this->defaultStorage->write($xmlPath, $xml);
                $invoice->setXmlPath($xmlPath);
            }

            // Generate and store PDF
            if (!$invoice->getPdfPath()) {
                $pdfContent = $this->pdfGenerator->generatePdf($xml);
                $pdfPath = $basePath . '.pdf';
                $this->defaultStorage->write($pdfPath, $pdfContent);
                $invoice->setPdfPath($pdfPath);
            }

            $this->entityManager->flush();
        } catch (\Throwable) {
            // PDF/XML generation failure should not block the issue operation
        }
    }

    private function notifyInvoiceChange(Invoice $invoice, string $type): void
    {
        $company = $invoice->getCompany();
        if (!$company) {
            return;
        }

        $this->centrifugo->queue(
            'invoices:company_' . $company->getId()->toRfc4122(),
            [
                'type' => $type,
                'invoice' => [
                    'id' => $invoice->getId()?->toRfc4122(),
                    'number' => $invoice->getNumber(),
                    'status' => $invoice->getStatus()->value,
                    'direction' => $invoice->getDirection()?->value,
                    'total' => $invoice->getTotal(),
                    'currency' => $invoice->getCurrency(),
                ],
            ],
        );
    }

    /**
     * Parse the stored UBL XML for an invoice and build a buyerSnapshot array.
     * Returns null if no XML is available or the buyer cannot be parsed.
     */
    private function buildBuyerSnapshotFromXml(Invoice $invoice): ?array
    {
        $xml = $this->xmlResolver->resolve($invoice);
        if (!$xml) {
            return null;
        }

        try {
            $parsed = $this->xmlParser->parse($xml);
        } catch (\Throwable) {
            return null;
        }

        if (!$parsed->buyer) {
            return null;
        }

        $buyer = $parsed->buyer;

        // Determine type: 13-digit numeric CIF = CNP (individual)
        $type = 'company';
        $cui = $buyer->cif;
        $cnp = null;

        if ($cui && preg_match('/^\d{13}$/', $cui)) {
            $type = 'individual';
            $cnp = $cui;
            $cui = null;
        } elseif ($cui === '0000000000000') {
            $type = 'individual';
            $cui = null;
        }

        return [
            'type' => $type,
            'name' => $buyer->name,
            'cui' => $cui,
            'cnp' => $cnp,
            'vatCode' => $buyer->vatCode,
            'isVatPayer' => $buyer->isVatPayer(),
            'registrationNumber' => $buyer->registrationNumber,
            'address' => $buyer->address,
            'city' => $buyer->city,
            'county' => $buyer->county,
            'country' => $buyer->country,
            'postalCode' => $buyer->postalCode,
            'email' => $buyer->email,
            'phone' => $buyer->phone,
            'bankName' => $buyer->bankName,
            'bankAccount' => $buyer->bankAccount,
            'clientCode' => null,
            'einvoiceIdentifiers' => null,
        ];
    }
}
