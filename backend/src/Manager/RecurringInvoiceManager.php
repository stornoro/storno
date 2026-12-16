<?php

namespace App\Manager;

use App\Entity\Company;
use App\Entity\RecurringInvoice;
use App\Entity\RecurringInvoiceLine;
use App\Enum\DocumentType;
use App\Manager\Trait\DocumentCalculationTrait;
use App\Repository\ClientRepository;
use App\Repository\DocumentSeriesRepository;
use App\Repository\ProductRepository;
use App\Repository\RecurringInvoiceRepository;
use App\Service\ExchangeRateService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

class RecurringInvoiceManager
{
    use DocumentCalculationTrait;
    public function __construct(
        private readonly RecurringInvoiceRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly DocumentSeriesRepository $documentSeriesRepository,
        private readonly ProductRepository $productRepository,
        private readonly ExchangeRateService $exchangeRateService,
    ) {}

    public function find(string $uuid): ?RecurringInvoice
    {
        $ri = $this->repository->findWithDetails($uuid);
        if ($ri) {
            $this->enrichWithEstimatedTotals([$ri]);
        }
        return $ri;
    }

    public function listByCompany(Company $company, array $filters = [], int $page = 1, int $limit = 20): array
    {
        $result = $this->repository->findByCompanyPaginated($company, $filters, $page, $limit);
        $this->enrichWithEstimatedTotals($result['data'] ?? []);
        return $result;
    }

    /**
     * How many issues of each frequency fall in an average month. The monthly estimate multiplies
     * the estimated total of a template by this: a weekly template issues 52 times a year, so
     * 52 / 12 times a month; a quarterly one a third of a time. A one-off template ("once") does
     * not repeat and is left out of the monthly estimate.
     */
    private const ISSUES_PER_MONTH = [
        'weekly' => 52 / 12,
        'monthly' => 1,
        'bimonthly' => 1 / 2,
        'quarterly' => 1 / 3,
        'semi_annually' => 1 / 6,
        'yearly' => 1 / 12,
    ];

    /**
     * Company-wide blocks and quick filter counts for the list page. The amounts are the estimated
     * totals with VAT (template prices, foreign reference prices at today's BNR rate), added per
     * currency only.
     *
     * @return array{summary: array<string, mixed>, counts: array<string, int>}
     */
    public function listSummary(Company $company): array
    {
        $counts = $this->repository->listCounts($company);

        $active = $this->repository->findActiveWithLines($company);
        $this->enrichWithEstimatedTotals($active);

        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $soon = (new \DateTimeImmutable('today +' . RecurringInvoiceRepository::DUE_SOON_DAYS . ' days'))->format('Y-m-d');

        $monthly = [];
        $dueTotals = [];
        $dueCount = 0;
        $next = null;
        foreach ($active as $ri) {
            $currency = $ri->getCurrency();
            $total = (float) ($ri->getEstimatedTotal() ?? $ri->getTotal());

            $perMonth = self::ISSUES_PER_MONTH[$ri->getFrequency()] ?? null;
            if ($perMonth !== null) {
                $monthly[$currency] = ($monthly[$currency] ?? 0.0) + $total * $perMonth;
            }

            // Same condition as the "due=soon" filter of the repository.
            $date = $ri->getNextIssuanceDate()?->format('Y-m-d');
            $stop = $ri->getStopDate()?->format('Y-m-d');
            if ($date !== null && $date >= $today && $date <= $soon && ($stop === null || $stop >= $date)) {
                $dueCount++;
                $dueTotals[$currency] = ($dueTotals[$currency] ?? 0.0) + $total;
                // Templates arrive ordered by next issue date, so the first one found is the next.
                $next ??= $this->summaryItem($ri) + ['nextIssuanceDate' => $date];
            }
        }

        $failed = $this->repository->findLatestFailed($company);

        return [
            'summary' => [
                'active' => ['count' => $counts['active'], 'monthlyTotals' => self::currencyList($monthly)],
                'dueSoon' => ['count' => $dueCount, 'totals' => self::currencyList($dueTotals), 'next' => $next],
                'failed' => [
                    'count' => $counts['failed'],
                    'latest' => $failed ? $this->summaryItem($failed) + [
                        'lastFailedAt' => $failed->getLastFailedAt()?->format(\DateTimeInterface::ATOM),
                        'lastFailureReason' => $failed->getLastFailureReason(),
                    ] : null,
                ],
            ],
            'counts' => $counts,
        ];
    }

    /** @return array{id: string, reference: ?string, clientName: ?string} */
    private function summaryItem(RecurringInvoice $ri): array
    {
        return [
            'id' => $ri->getId()->toRfc4122(),
            'reference' => $ri->getReference(),
            'clientName' => $ri->getClientName(),
        ];
    }

    /**
     * @param array<string, float> $byCurrency
     *
     * @return list<array{currency: string, amount: string}> largest amount first
     */
    private static function currencyList(array $byCurrency): array
    {
        arsort($byCurrency);
        $list = [];
        foreach ($byCurrency as $currency => $amount) {
            $list[] = ['currency' => (string) $currency, 'amount' => number_format($amount, 2, '.', '')];
        }

        return $list;
    }

    public function enrichWithEstimatedTotals(array $recurringInvoices): void
    {
        // Collect all reference currencies needed
        $currencies = [];
        foreach ($recurringInvoices as $ri) {
            if ($ri instanceof RecurringInvoice) {
                foreach ($ri->getLines() as $line) {
                    $ref = $line->getReferenceCurrency();
                    if ($ref) {
                        $currencies[$ref] = true;
                    }
                }
            }
        }

        // Resolve rates (currency => float)
        $rates = [];
        foreach (array_keys($currencies) as $currency) {
            $rate = $this->exchangeRateService->getRate($currency);
            if ($rate !== null) {
                $rates[$currency] = $rate;
            }
        }

        foreach ($recurringInvoices as $ri) {
            if ($ri instanceof RecurringInvoice) {
                if ($ri->hasReferenceCurrencyLines() && !empty($rates)) {
                    $amounts = $ri->computeEstimatedAmounts($rates);
                    $ri->setEstimatedAmounts($amounts['subtotal'], $amounts['vatTotal'], $amounts['total']);
                } else {
                    $ri->setEstimatedAmounts($ri->getSubtotal(), $ri->getVatTotal(), $ri->getTotal());
                }
            }
        }
    }

    public function create(Company $company, array $data): RecurringInvoice
    {
        $ri = new RecurringInvoice();
        $ri->setCompany($company);
        $ri->setCreatedAt(new \DateTimeImmutable());

        $this->applyData($ri, $data, $company);

        $this->setLines($ri, $data['lines'] ?? []);

        $this->entityManager->persist($ri);
        $this->entityManager->flush();

        return $ri;
    }

    public function update(RecurringInvoice $ri, array $data): RecurringInvoice
    {
        $company = $ri->getCompany();
        $ri->setUpdatedAt(new \DateTimeImmutable());

        $this->applyData($ri, $data, $company);

        if (isset($data['lines'])) {
            $ri->clearLines();
            $this->entityManager->flush();
            $this->setLines($ri, $data['lines']);
        }

        $this->entityManager->flush();

        return $ri;
    }

    public function delete(RecurringInvoice $ri): void
    {
        $ri->setDeletedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
    }

    public function toggle(RecurringInvoice $ri): RecurringInvoice
    {
        $ri->setIsActive(!$ri->isActive());
        $ri->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        return $ri;
    }

    private function applyData(RecurringInvoice $ri, array $data, ?Company $company): void
    {
        if (isset($data['reference'])) {
            $ri->setReference($data['reference']);
        }
        if (isset($data['documentType'])) {
            $ri->setDocumentType(DocumentType::from($data['documentType']));
        }
        if (isset($data['currency'])) {
            $ri->setCurrency($data['currency']);
        }
        if (array_key_exists('invoiceTypeCode', $data)) {
            $ri->setInvoiceTypeCode($data['invoiceTypeCode'] ?: null);
        }
        if (array_key_exists('isActive', $data)) {
            $ri->setIsActive((bool) $data['isActive']);
        }

        // Schedule
        if (isset($data['frequency'])) {
            $ri->setFrequency($data['frequency']);
        }
        if (isset($data['frequencyDay'])) {
            $day = (int) $data['frequencyDay'];
            // Cap to 28 for month-based frequencies to avoid month-end ambiguity
            if (in_array($ri->getFrequency(), ['once', 'monthly', 'bimonthly', 'quarterly', 'semi_annually', 'yearly'], true) && $day > 28) {
                $day = 28;
            }
            $ri->setFrequencyDay($day);
        }
        if (array_key_exists('frequencyMonth', $data)) {
            $ri->setFrequencyMonth($data['frequencyMonth'] !== null ? (int) $data['frequencyMonth'] : null);
        }
        if (isset($data['nextIssuanceDate'])) {
            $nextDate = new \DateTime($data['nextIssuanceDate']);
            $ri->setNextIssuanceDate($nextDate);

            // Auto-derive frequencyDay from the next issuance date when not explicitly provided.
            // This keeps the monthly anchor aligned with the chosen next date so the scheduler
            // doesn't snap subsequent issuances to an unrelated day.
            if (!isset($data['frequencyDay'])
                && in_array($ri->getFrequency(), ['monthly', 'bimonthly', 'quarterly', 'semi_annually', 'yearly'], true)
            ) {
                $ri->setFrequencyDay(min((int) $nextDate->format('j'), 28));
            }

            // Same idea for yearly: align frequencyMonth with the next date if unspecified.
            if (!array_key_exists('frequencyMonth', $data)
                && $ri->getFrequency() === 'yearly'
                && $ri->getFrequencyMonth() === null
            ) {
                $ri->setFrequencyMonth((int) $nextDate->format('n'));
            }
        }
        if (array_key_exists('stopDate', $data)) {
            $ri->setStopDate($data['stopDate'] ? new \DateTime($data['stopDate']) : null);
        }

        // Due date config
        if (array_key_exists('dueDateType', $data)) {
            $ri->setDueDateType($data['dueDateType']);
        }
        if (array_key_exists('dueDateDays', $data)) {
            $ri->setDueDateDays($data['dueDateDays'] !== null ? (int) $data['dueDateDays'] : null);
        }
        if (array_key_exists('dueDateFixedDay', $data)) {
            $ri->setDueDateFixedDay($data['dueDateFixedDay'] !== null ? (int) $data['dueDateFixedDay'] : null);
        }

        // Client
        if (array_key_exists('clientId', $data)) {
            if (!empty($data['clientId'])) {
                $client = $this->clientRepository->find(Uuid::fromString($data['clientId']));
                if (!$client || !$company || !$client->getCompany()?->getId()?->equals($company->getId())) {
                    throw new \DomainException('Client not found.');
                }
                $ri->setClient($client);
            } else {
                $ri->setClient(null);
            }
        }

        // Document series
        if (array_key_exists('documentSeriesId', $data)) {
            if (!empty($data['documentSeriesId'])) {
                $series = $this->documentSeriesRepository->find(Uuid::fromString($data['documentSeriesId']));
                if ($series && $company && $series->getCompany()?->getId()->equals($company->getId())) {
                    $ri->setDocumentSeries($series);
                }
            } else {
                $ri->setDocumentSeries(null);
            }
        }

        // Notes
        if (array_key_exists('notes', $data)) {
            $ri->setNotes($data['notes']);
        }
        if (array_key_exists('paymentTerms', $data)) {
            $ri->setPaymentTerms($data['paymentTerms']);
        }
        if (array_key_exists('balance', $data)) {
            $ri->setBalance($data['balance'] !== null && $data['balance'] !== '' ? number_format((float) $data['balance'], 2, '.', '') : null);
        }
        if (array_key_exists('balanceStep', $data)) {
            $ri->setBalanceStep($data['balanceStep'] !== null ? (string) $data['balanceStep'] : null);
        }

        // Auto-email
        if (array_key_exists('autoEmailEnabled', $data)) {
            $ri->setAutoEmailEnabled((bool) $data['autoEmailEnabled']);
        }
        if (array_key_exists('autoEmailTime', $data)) {
            $ri->setAutoEmailTime($data['autoEmailTime'] ?: null);
        }
        if (array_key_exists('autoEmailDayOffset', $data)) {
            $ri->setAutoEmailDayOffset((int) $data['autoEmailDayOffset']);
        }

        // Penalties
        if (array_key_exists('penaltyEnabled', $data)) {
            $ri->setPenaltyEnabled((bool) $data['penaltyEnabled']);
        }
        if (array_key_exists('penaltyPercentPerDay', $data)) {
            $ri->setPenaltyPercentPerDay($data['penaltyPercentPerDay'] !== null ? (string) $data['penaltyPercentPerDay'] : null);
        }
        if (array_key_exists('penaltyGraceDays', $data)) {
            $ri->setPenaltyGraceDays($data['penaltyGraceDays'] !== null ? (int) $data['penaltyGraceDays'] : null);
        }
    }

    private function setLines(RecurringInvoice $ri, array $linesData): void
    {
        foreach ($linesData as $i => $lineData) {
            $line = new RecurringInvoiceLine();
            $this->populateLineFields($line, $lineData, $i + 1, $ri->getCompany());

            // Recurring-specific fields
            if (isset($lineData['priceRule'])) {
                $line->setPriceRule($lineData['priceRule']);
            }
            if (array_key_exists('referenceCurrency', $lineData)) {
                $line->setReferenceCurrency($lineData['referenceCurrency'] ?: null);
            }
            if (array_key_exists('markupPercent', $lineData)) {
                $line->setMarkupPercent($lineData['markupPercent'] !== null ? (string) $lineData['markupPercent'] : null);
            }
            if (array_key_exists('priceExpression', $lineData)) {
                $line->setPriceExpression($lineData['priceExpression'] !== null ? (string) $lineData['priceExpression'] : null);
            }

            // Product link
            if (!empty($lineData['productId'])) {
                $product = $this->productRepository->find(Uuid::fromString($lineData['productId']));
                if (!$product || !$product->getCompany()?->getId()?->equals($ri->getCompany()?->getId())) {
                    throw new \DomainException('Product not found.');
                }
                $line->setProduct($product);
            }

            $ri->addLine($line);
        }
    }
}
