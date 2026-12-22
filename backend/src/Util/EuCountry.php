<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Whether a country is a member state of the EU.
 *
 * Greece has two codes: ISO 3166 says GR, which is what a client or a company
 * stores as its country, and the VAT system says EL, which is the prefix of a
 * Greek VAT number. A list holding only one of them treats a Greek buyer as
 * outside the EU, so both are members here.
 */
final class EuCountry
{
    private const MEMBERS = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
        'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV',
        'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    public static function isMember(?string $country): bool
    {
        return $country !== null && in_array(strtoupper(trim($country)), self::MEMBERS, true);
    }
}
