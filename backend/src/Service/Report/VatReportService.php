<?php

namespace App\Service\Report;

use App\Entity\Company;
use App\Enum\DocumentStatus;
use App\Enum\InvoiceDirection;
use App\Entity\VatRate;
use App\Repository\InvoiceRepository;
use App\Repository\VatRateRepository;
use App\Service\ExchangeRateService;

class VatReportService
{
    /**
     * EU member states other than Romania: the possible states of consumption of the
     * OSS return (the Union scheme). Northern Ireland (XI) is in the VAT area for goods only.
     */
    public const OSS_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'EL', 'HU', 'IE', 'IT',
        'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'SK', 'SI', 'ES', 'SE', 'XI',
    ];

    /** The single account ANAF collects the special VAT return (D398, OSS) into, as printed on its receipts. */
    public const OSS_PAYMENT = [
        'iban' => 'RO30RNCB0090000695510027',
        'bic' => 'RNCBROBU',
        'bank' => 'Banca Comercială Română',
        'beneficiary' => 'Direcția Generală Regională a Finanțelor Publice București',
        'beneficiaryCif' => '4193117',
        'currency' => 'EUR',
    ];

    /**
     * Romanian VAT rates in force, by date. Law 141/2025 replaced 19 / 9 / 5 % with 21 / 11 %
     * on 2025-08-01. A VatRate row has no validity dates, so this schedule decides which of a
     * company's configured rates belong to a period.
     */
    private const LEGAL_RATES = [
        ['from' => null, 'to' => '2025-07-31', 'rates' => ['19.00', '9.00', '5.00', '0.00']],
        ['from' => '2025-08-01', 'to' => null, 'rates' => ['21.00', '11.00', '0.00']],
    ];

    public function __construct(
        private readonly InvoiceRepository $invoiceRepository,
        private readonly ExchangeRateService $exchangeRates,
        private readonly VatRateRepository $vatRateRepository,
    ) {}

    /**
     * The quarterly OSS (One Stop Shop, Union scheme) view of the sales: VAT charged to
     * consumers in other EU member states at the rate of their country, grouped by state of
     * consumption, rate and invoice currency, and converted to euro — the currency of the
     * special VAT return (D398) — at the ECB reference rate of the last day of the quarter
     * or, when none was published that day, the next publication. The return and the
     * payment are due by the end of the month that follows the quarter.
     *
     * Counts only outgoing invoices to buyers who are not VAT registered (B2C) in an EU
     * country other than Romania, and only their lines that carry VAT; business buyers
     * (reverse charge) and domestic or non-EU sales are left out. Amounts in euro are null
     * when the ECB has no rate yet (a quarter still running or in the future).
     */
    public function generateOss(Company $company, int $year, int $quarter): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, ($quarter - 1) * 3 + 1));
        $to = $from->modify('+3 months -1 day');
        $dueDate = $to->modify('last day of next month');

        // Same selection as the D398 populator: drafts, cancelled, rejected and converted documents are out.
        $invoices = $this->invoiceRepository->findForVatReturn($company, $from, $to->setTime(23, 59, 59));

        $buckets = [];      // country => rate => currency => ['taxableBase', 'vatAmount']
        $perCountry = [];   // country => invoice ids
        $currencies = [];
        foreach ($invoices as $invoice) {
            if ($invoice->getDirection() !== InvoiceDirection::OUTGOING) {
                continue;
            }
            $snapshot = $invoice->getBuyerSnapshot() ?? [];
            $client = $invoice->getClient();
            $country = strtoupper(trim((string) ($snapshot['country'] ?? $client?->getCountry() ?? '')));
            if ($country === 'GR') {
                $country = 'EL'; // ISO code vs the EU VAT code
            }
            $vatPayer = (bool) ($snapshot['isVatPayer'] ?? $client?->isVatPayer() ?? false);
            if ($vatPayer || !in_array($country, self::OSS_COUNTRIES, true)) {
                continue;
            }
            $currency = strtoupper($invoice->getCurrency() ?: 'RON');
            $counted = false;
            foreach ($invoice->getLines() as $line) {
                if (bccomp($line->getVatAmount(), '0', 2) <= 0) {
                    continue;
                }
                $rate = number_format((float) $line->getVatRate(), 2, '.', '');
                $bucket = &$buckets[$country][$rate][$currency];
                $bucket ??= ['taxableBase' => '0.00', 'vatAmount' => '0.00'];
                $bucket['taxableBase'] = bcadd($bucket['taxableBase'], $line->getLineTotal(), 2);
                $bucket['vatAmount'] = bcadd($bucket['vatAmount'], $line->getVatAmount(), 2);
                unset($bucket);
                $counted = true;
            }
            if ($counted) {
                $perCountry[$country][] = $invoice->getId()?->toRfc4122() ?? (string) spl_object_id($invoice);
                $currencies[$currency] = true;
            }
        }

        // Euro per unit of each invoice currency at the quarter-end ECB reference rate.
        $exchange = ['date' => null, 'rates' => [], 'missing' => []];
        $eur = $this->exchangeRates->getRateForDate('EUR', $to, true); // RON per EUR
        foreach (array_keys($currencies) as $currency) {
            if ($currency === 'EUR') {
                $exchange['rates']['EUR'] = ['eurPerUnit' => '1.000000', 'unitsPerEur' => '1.0000'];
                continue;
            }
            $cur = $this->exchangeRates->getRateForDate($currency, $to, true); // RON per unit
            if ($eur === null || $cur === null || $cur['rate'] <= 0) {
                $exchange['missing'][] = $currency;
                continue;
            }
            $exchange['date'] ??= $eur['date'];
            $exchange['rates'][$currency] = [
                'eurPerUnit' => number_format($cur['rate'] / $eur['rate'], 6, '.', ''),
                'unitsPerEur' => number_format($eur['rate'] / $cur['rate'], 4, '.', ''),
            ];
        }
        if ($exchange['date'] === null && $eur !== null && $currencies !== []) {
            $exchange['date'] = $eur['date'];
        }

        ksort($buckets);
        $countries = [];
        $totals = ['taxableBaseEur' => '0.00', 'vatAmountEur' => '0.00', 'invoiceCount' => 0, 'complete' => true];
        foreach ($buckets as $country => $byRate) {
            ksort($byRate, SORT_NUMERIC);
            $row = ['country' => $country, 'rates' => [], 'taxableBaseEur' => '0.00', 'vatAmountEur' => '0.00', 'invoiceCount' => count(array_unique($perCountry[$country] ?? []))];
            $complete = true;
            foreach ($byRate as $rate => $byCurrency) {
                foreach ($byCurrency as $currency => $bucket) {
                    $factor = $exchange['rates'][$currency]['eurPerUnit'] ?? null;
                    $baseEur = $factor === null ? null : bcmul($bucket['taxableBase'], $factor, 2);
                    $vatEur = $factor === null ? null : bcmul($bucket['vatAmount'], $factor, 2);
                    $row['rates'][] = [
                        'vatRate' => $rate,
                        'currency' => $currency,
                        'taxableBase' => $bucket['taxableBase'],
                        'vatAmount' => $bucket['vatAmount'],
                        'taxableBaseEur' => $baseEur,
                        'vatAmountEur' => $vatEur,
                    ];
                    if ($baseEur === null) {
                        $complete = false;
                        continue;
                    }
                    $row['taxableBaseEur'] = bcadd($row['taxableBaseEur'], $baseEur, 2);
                    $row['vatAmountEur'] = bcadd($row['vatAmountEur'], $vatEur, 2);
                }
            }
            if (!$complete) {
                $row['taxableBaseEur'] = $row['vatAmountEur'] = null;
                $totals['complete'] = false;
            } else {
                $totals['taxableBaseEur'] = bcadd($totals['taxableBaseEur'], $row['taxableBaseEur'], 2);
                $totals['vatAmountEur'] = bcadd($totals['vatAmountEur'], $row['vatAmountEur'], 2);
            }
            $totals['invoiceCount'] += $row['invoiceCount'];
            $countries[] = $row;
        }
        if (!$totals['complete']) {
            $totals['taxableBaseEur'] = $totals['vatAmountEur'] = null;
        }

        $vatCode = $company->getVatCode() ?: 'RO' . $company->getCif();

        return [
            'period' => sprintf('%04d-Q%d', $year, $quarter),
            'year' => $year,
            'quarter' => $quarter,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'ossEnabled' => $company->isOss(),
            'currency' => 'EUR',
            'exchange' => $exchange + ['source' => 'ECB'],
            'countries' => $countries,
            'totals' => $totals,
            'payment' => self::OSS_PAYMENT + [
                'dueDate' => $dueDate->format('Y-m-d'),
                'reference' => sprintf('RO/%s/Q%d.%04d', $vatCode, $quarter, $year),
            ],
        ];
    }

    public function generate(Company $company, int $year, int $month): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));

        return $this->generateFor($company, ['from' => $from, 'to' => $from->modify('last day of this month'), 'period' => sprintf('%04d-%02d', $year, $month)]);
    }

    /**
     * The VAT summary of any period with optional filters.
     *
     * Options: `from` / `to` (DateTimeInterface, inclusive), `period` (label), `direction`
     * (outgoing | incoming), `clientId`, `supplierId`, `currency` (ISO code), `vatRate`
     * (only the lines at that rate count, and the totals are then summed from those lines),
     * `documentType` (invoice | credit_note), `finalOnly` (leave drafts, rejected and
     * converted documents out; cancelled ones are always out).
     *
     * The rate rows are the company's active configured rates that were legal in the period,
     * plus every rate the period's documents actually use; with a `vatRate` filter, only that
     * rate. `availableVatRates` lists the same rates without the filter, for a rate picker.
     *
     * @param array{from: \DateTimeInterface, to: \DateTimeInterface, period?: string, direction?: string|null, clientId?: string|null, supplierId?: string|null, currency?: string|null, vatRate?: string|float|null, documentType?: string|null, finalOnly?: bool} $options
     */
    public function generateFor(Company $company, array $options): array
    {
        $from = \DateTimeImmutable::createFromInterface($options['from'])->setTime(0, 0);
        $to = \DateTimeImmutable::createFromInterface($options['to'])->setTime(23, 59, 59);
        $direction = $options['direction'] ?? null;
        $vatRate = isset($options['vatRate']) && $options['vatRate'] !== '' ? number_format((float) $options['vatRate'], 2, '.', '') : null;
        $finalOnly = (bool) ($options['finalOnly'] ?? false);

        $repoFilters = [
            'dateFrom' => $from->format('Y-m-d'),
            'dateTo' => $to->format('Y-m-d H:i:s'),
            'excludeCancelled' => true,
        ];
        if ($direction !== null) {
            $repoFilters['direction'] = $direction;
        }
        foreach (['clientId', 'supplierId', 'currency'] as $key) {
            if (!empty($options[$key])) {
                $repoFilters[$key] = $options[$key];
            }
        }
        if (!empty($options['documentType'])) {
            $repoFilters['type'] = $options['documentType'];
        }

        if ($finalOnly) {
            $repoFilters['excludeStatuses'] = [DocumentStatus::DRAFT, DocumentStatus::REJECTED, DocumentStatus::CONVERTED];
        }

        $summary = [
            'period' => $options['period'] ?? sprintf('%s..%s', $from->format('Y-m-d'), $to->format('Y-m-d')),
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'filters' => [
                'direction' => $direction,
                'clientId' => $options['clientId'] ?? null,
                'supplierId' => $options['supplierId'] ?? null,
                'currency' => $options['currency'] ?? null,
                'vatRate' => $vatRate,
                'documentType' => $options['documentType'] ?? null,
                'finalOnly' => $finalOnly,
            ],
            'outgoing' => [],
            'incoming' => [],
            'totals' => [
                'outgoing' => ['taxableBase' => '0.00', 'vatAmount' => '0.00', 'total' => '0.00'],
                'incoming' => ['taxableBase' => '0.00', 'vatAmount' => '0.00', 'total' => '0.00'],
            ],
        ];
        $counts = ['outgoing' => 0, 'incoming' => 0];
        $currencies = [];

        // Summed in SQL over every matching invoice, so the figures hold for a period of any size.
        // An invoice without a direction counts as incoming.
        foreach ($this->invoiceRepository->summarizeVatByCompanyFiltered($company, $repoFilters, $vatRate) as $dirValue => $data) {
            $dir = $dirValue === InvoiceDirection::OUTGOING->value ? 'outgoing' : 'incoming';

            foreach ($data['rates'] as $rawRate => $sums) {
                $rate = $this->normalizeRate((string) $rawRate);
                $summary[$dir][$rate] ??= ['taxableBase' => '0.00', 'vatAmount' => '0.00'];
                $summary[$dir][$rate]['taxableBase'] = bcadd($summary[$dir][$rate]['taxableBase'], $sums['taxableBase'], 2);
                $summary[$dir][$rate]['vatAmount'] = bcadd($summary[$dir][$rate]['vatAmount'], $sums['vatAmount'], 2);
            }

            foreach (['taxableBase', 'vatAmount', 'total'] as $field) {
                $summary['totals'][$dir][$field] = bcadd($summary['totals'][$dir][$field], $data['totals'][$field], 2);
            }
            $counts[$dir] += $data['totals']['count'];
            foreach ($data['currencies'] as $currency) {
                $currencies[strtoupper($currency ?: 'RON')] = true;
            }
        }

        // Rows: the configured rates of the period plus the rates in use, highest first.
        $usedRates = [];
        foreach (['outgoing', 'incoming'] as $dir) {
            foreach (array_keys($summary[$dir]) as $rate) {
                $usedRates[(string) $rate] = true;
            }
        }
        if ($vatRate !== null) {
            // The sums above only hold the filtered rate; the picker still needs every rate of the period.
            $usedRates = [];
            foreach ($this->invoiceRepository->findUsedVatRates($company, $repoFilters) as $rate) {
                $usedRates[$this->normalizeRate((string) $rate)] = true;
            }
        }
        $available = array_fill_keys($this->configuredRatesFor($company, $from, $to), true) + $usedRates;
        $available = array_map('strval', array_keys($available));
        usort($available, static fn (string $a, string $b) => bccomp($b, $a, 2));
        $summary['availableVatRates'] = $available;

        $rows = $vatRate !== null ? [$vatRate] : $available;
        foreach (['outgoing', 'incoming'] as $dir) {
            $buckets = [];
            foreach ($rows as $rate) {
                $buckets[$rate] = $summary[$dir][$rate] ?? ['taxableBase' => '0.00', 'vatAmount' => '0.00'];
            }
            $summary[$dir] = $buckets;
        }

        // Compute net VAT position
        $summary['netVat'] = bcsub(
            $summary['totals']['outgoing']['vatAmount'],
            $summary['totals']['incoming']['vatAmount'],
            2
        );
        $summary['invoiceCount'] = $counts;
        $currencies = array_keys($currencies);
        sort($currencies);
        $summary['currencies'] = $currencies;

        return $summary;
    }

    /**
     * The company's active configured rates that were legal on at least one day of the period,
     * normalized to two decimals. A company without configured rates gets the legal ones.
     *
     * @return list<string>
     */
    private function configuredRatesFor(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $legal = [];
        foreach (self::LEGAL_RATES as $period) {
            if (($period['from'] === null || $to->format('Y-m-d') >= $period['from'])
                && ($period['to'] === null || $from->format('Y-m-d') <= $period['to'])) {
                foreach ($period['rates'] as $rate) {
                    $legal[$rate] = true;
                }
            }
        }

        $configured = array_map(
            fn (VatRate $r) => $this->normalizeRate((string) $r->getRate()),
            $this->vatRateRepository->findActiveByCompany($company),
        );
        if ($configured === []) {
            return array_keys($legal);
        }

        return array_values(array_unique(array_filter($configured, static fn (string $r) => isset($legal[$r]))));
    }

    private function normalizeRate(string $rate): string
    {
        return number_format((float) $rate, 2, '.', '');
    }
}
