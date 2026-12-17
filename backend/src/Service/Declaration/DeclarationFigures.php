<?php

declare(strict_types=1);

namespace App\Service\Declaration;

/**
 * The main totals of a D300, D394 or D406, under the same names whether they come from the data a
 * populator returns or from the XML of a return made in another program.
 */
final class DeclarationFigures
{
    /** D394 operation type => [field, has VAT]. */
    private const D394_TYPES = [
        'L' => ['sales', true],
        'LS' => ['sales_exempt', false],
        'V' => ['sales_reverse_charge', false],
        'A' => ['purchases', true],
        'AI' => ['purchases', true],
        'AS' => ['purchases_without_vat', false],
        'N' => ['purchases_without_vat', false],
        'C' => ['purchases_reverse_charge', true],
    ];

    /**
     * @param array<string, mixed> $data `rows` (D300), `partners` (D394), `totals` and `accounts` (D406)
     *
     * @return array<string, string>|null null when the data does not hold the totals
     */
    public static function fromData(string $type, array $data): ?array
    {
        return match ($type) {
            'd300' => self::d300(is_array($data['rows'] ?? null) ? $data['rows'] : []),
            'd394' => is_array($data['partners'] ?? null) ? self::d394($data['partners']) : null,
            'd406' => self::d406($data),
            default => null,
        };
    }

    /** @return array<string, string>|null */
    public static function fromXml(string $type, string $xml): ?array
    {
        $doc = new \DOMDocument();
        if (!@$doc->loadXML($xml, \LIBXML_NONET) || $doc->documentElement === null) {
            return null;
        }
        $attributes = static function (\DOMElement $element): array {
            $out = [];
            foreach ($element->attributes as $attribute) {
                $out[$attribute->name] = $attribute->value;
            }

            return $out;
        };
        if ($type === 'd300') {
            return self::d300($attributes($doc->documentElement));
        }
        if ($type === 'd394') {
            $rows = [];
            foreach ($doc->getElementsByTagNameNS('*', 'op1') as $element) {
                $rows[] = $attributes($element);
            }

            return self::d394($rows);
        }

        return null;
    }

    /** @param array<string, mixed> $rows */
    private static function d300(array $rows): ?array
    {
        if (!isset($rows['R17_2']) && !isset($rows['R32_2'])) {
            return null;
        }
        $get = static fn (string $key): string => (string) (int) ($rows[$key] ?? 0);

        return [
            'collected_base' => $get('R17_1'),
            'collected_vat' => $get('R17_2'),
            'deductible_base' => $get('R27_1'),
            'deductible_vat' => $get('R32_2'),
            'net_vat' => bcsub($get('R17_2'), $get('R32_2'), 0),
            'to_pay' => $get('R41_2'),
            'to_recover' => $get('R42_2'),
        ];
    }

    /** @param list<array<string, mixed>> $rows the op1 rows */
    private static function d394(array $rows): array
    {
        $out = [];
        foreach (self::D394_TYPES as [$field, $vat]) {
            $out[$field . '_base'] = '0';
            if ($vat) {
                $out[$field . '_vat'] = '0';
            }
        }
        foreach ($rows as $row) {
            [$field, $vat] = self::D394_TYPES[$row['tip'] ?? ''] ?? [null, false];
            if ($field === null) {
                continue;
            }
            $out[$field . '_base'] = bcadd($out[$field . '_base'], (string) (int) ($row['baza'] ?? 0), 0);
            if ($vat) {
                $out[$field . '_vat'] = bcadd($out[$field . '_vat'], (string) (int) ($row['tva'] ?? 0), 0);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private static function d406(array $data): ?array
    {
        $totals = $data['totals'] ?? null;
        if (!is_array($totals) || !isset($totals['sales'])) {
            return null;
        }

        return [
            'sales_net' => (string) $totals['sales']['net'],
            'sales_vat' => (string) $totals['sales']['vat'],
            'purchases_net' => (string) ($totals['purchases']['net'] ?? '0.00'),
            'purchases_vat' => (string) ($totals['purchases']['vat'] ?? '0.00'),
            'payments_received' => (string) ($totals['payments']['received'] ?? '0.00'),
            'payments_made' => (string) ($totals['payments']['paid'] ?? '0.00'),
            'ledger_debit' => (string) ($totals['ledger']['debit'] ?? '0.00'),
        ];
    }
}
