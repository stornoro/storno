<?php

namespace App\Service\Declaration\Populator;

use App\Entity\Company;
use App\Enum\InvoiceDirection;
use App\Repository\InvoiceRepository;
use App\Service\Declaration\DeclarationDataPopulatorInterface;
use App\Service\Declaration\InvoiceRonConverter;

/**
 * Populates D392 (Declaratie informativa operatiuni intracomunitare) — goods only.
 * Similar to D390 but filters to intra-community goods operations only (VAT category K).
 * Amounts are in lei, see RonConversion.
 */
class D392Populator implements DeclarationDataPopulatorInterface
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PL', 'PT', 'SK', 'SI', 'ES', 'SE',
    ];

    public function __construct(
        private readonly InvoiceRepository $invoiceRepository,
        private readonly InvoiceRonConverter $ronConverter,
    ) {}

    public function supportsType(string $type): bool
    {
        return $type === 'd392';
    }

    public function populate(Company $company, int $year, int $month, string $periodType): array
    {
        $dateFrom = new \DateTime(sprintf('%04d-%02d-01', $year, $month));
        $dateTo = (clone $dateFrom)->modify('last day of this month');

        // Every invoice of the period, read in batches so memory stays flat for any volume.
        $invoices = $this->invoiceRepository->iterateByCompanyFiltered($company, [
            'dateFrom' => $dateFrom->format('Y-m-d'),
            'dateTo' => $dateTo->format('Y-m-d'),
            'excludeCancelled' => true,
        ]);

        $ron = $this->ronConverter->open();
        $operations = [];
        $totals = ['nrOPI' => 0, 'bazaL' => '0', 'bazaA' => '0', 'totalBaza' => '0'];

        foreach ($invoices as $invoice) {
            $direction = $invoice->getDirection();
            if ($direction === null) {
                continue;
            }

            $client = $invoice->getClient();
            $partnerCountry = strtoupper($client?->getCountry() ?? '');

            if ($partnerCountry === 'RO' || $partnerCountry === '' || !in_array($partnerCountry, self::EU_COUNTRIES, true)) {
                continue;
            }

            $isSale = $direction === InvoiceDirection::OUTGOING;
            $partnerCif = $isSale ? $invoice->getReceiverCif() : $invoice->getSenderCif();
            $partnerName = $isSale ? $invoice->getReceiverName() : $invoice->getSenderName();

            if (empty($partnerCif)) {
                continue;
            }

            // Only include lines with VAT category K (intra-community goods)
            $goodsBase = '0';
            foreach ($invoice->getLines() as $line) {
                if ($line->getVatCategoryCode() === 'K') {
                    $goodsBase = bcadd($goodsBase, $ron->amount($line->getLineTotal(), $invoice), 2);
                }
            }

            if (bccomp($goodsBase, '0', 2) === 0) {
                continue;
            }

            $tip = $isSale ? 'L' : 'A';
            $key = $tip . '_' . $partnerCountry . '_' . $partnerCif;

            if (!isset($operations[$key])) {
                $operations[$key] = [
                    'tip' => $tip,
                    'tara' => $partnerCountry,
                    'codO' => $partnerCif,
                    'denO' => $partnerName ?? '',
                    'baza' => '0',
                ];
            }

            $operations[$key]['baza'] = bcadd($operations[$key]['baza'], $goodsBase, 2);

            $totals['nrOPI']++;
            $totalKey = 'baza' . $tip;
            $totals[$totalKey] = bcadd($totals[$totalKey], $goodsBase, 2);
            $totals['totalBaza'] = bcadd($totals['totalBaza'], $goodsBase, 2);
        }

        $ron->assertComplete();

        return [
            'operations' => array_values($operations),
            'rezumat' => $totals,
        ];
    }
}
