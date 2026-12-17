<?php

namespace App\Util;

use App\Enum\InvoiceTypeCode;

/**
 * Which VAT mention a document needs, from the VAT categories of its lines and its type. The
 * categories are the ones the e-Factura XML gives an exemption reason for.
 */
final class VatExemption
{
    /** Text that shows a mention is already on the document, lower case, without diacritics. */
    private const WORDING = [
        'vat_mention_reverse_charge' => ['taxare inversa', 'reverse charge', 'autoliquidation', 'steuerschuldnerschaft'],
        'vat_mention_margin_travel' => ['regimul marjei', 'margin scheme', 'regime particulier', 'sonderregelung'],
        'vat_mention_margin_goods' => ['regimul marjei', 'margin scheme', 'regime particulier', 'sonderregelung'],
        'vat_mention_exempt' => ['scutit', 'exempt from vat', 'vat exempt', 'exonere', 'steuerfrei', 'steuerbefreit'],
        'vat_mention_intra_community' => ['livrare intracomunitara', 'intra-community supply', 'livraison intracommunautaire', 'innergemeinschaftliche lieferung'],
        'vat_mention_export' => ['export in afara ue', 'scutit de tva', 'scutita de tva', 'export outside the eu', 'exportation hors', 'ausfuhrlieferung'],
        'vat_mention_not_subject' => ['nu se supune tva', 'neimpozabil', 'netaxabil', 'not subject to vat', 'non soumis a la tva', 'nicht steuerbar'],
    ];

    /** The category a line really has, given its rate: S at 0% is Z, a zero-rate category with a rate is S. */
    public static function normalizeCategory(string $category, string $vatRate): string
    {
        $rate = (float) $vatRate;
        if ($category === 'S' && $rate === 0.0) {
            return 'Z';
        }
        if (in_array($category, ['Z', 'E', 'AE', 'K', 'G', 'O'], true) && $rate > 0.0) {
            return 'S';
        }

        return $category;
    }

    /**
     * @param iterable<object> $lines document lines with getVatCategoryCode() and getVatRate()
     * @return list<string> keys of the `pdf` translation domain, each once
     */
    public static function mentions(iterable $lines, ?string $invoiceTypeCode): array
    {
        $mentions = $invoiceTypeCode === InvoiceTypeCode::REVERSE_CHARGE->value ? ['vat_mention_reverse_charge' => true] : [];
        foreach ($lines as $line) {
            $key = match (self::normalizeCategory($line->getVatCategoryCode(), $line->getVatRate())) {
                'AE' => 'vat_mention_reverse_charge',
                'K' => 'vat_mention_intra_community',
                'G' => 'vat_mention_export',
                'O' => 'vat_mention_not_subject',
                'E' => match ($invoiceTypeCode) {
                    InvoiceTypeCode::SERVICES_ART_311->value => 'vat_mention_margin_travel',
                    InvoiceTypeCode::SALES_ART_312->value => 'vat_mention_margin_goods',
                    default => 'vat_mention_exempt',
                },
                default => null,
            };
            if ($key !== null) {
                $mentions[$key] = true;
            }
        }

        return array_keys($mentions);
    }

    public static function isMentionedIn(string $mention, string $text): bool
    {
        $text = mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D)));
        foreach (self::WORDING[$mention] ?? [] as $wording) {
            if (str_contains($text, $wording)) {
                return true;
            }
        }

        return false;
    }
}
