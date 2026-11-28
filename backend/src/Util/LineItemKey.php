<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Turns an invoice line description into the identity of the item it bills.
 *
 * Suppliers write the billed period into the description, so one service arrives every month
 * under a new name ("SERVICII ADMINISTRARE (ABC) lt;br gt;28/08/2026 27/09/2026"). Reports that
 * group by the raw text show ten small rows for one item and can never compare its price with
 * last month's. This class removes what changes from one invoice to the next (HTML leftovers,
 * dates, periods, month names followed by a year) and keeps the period as data.
 *
 * Other numbers stay: a quantity in the name ("Hartie A4 500 coli"), a contract or meter number
 * tell two items apart, and merging two different items is worse than failing to merge one.
 */
final class LineItemKey
{
    private const MONTHS = [
        'ianuarie' => 1, 'ian' => 1, 'january' => 1, 'jan' => 1,
        'februarie' => 2, 'feb' => 2, 'february' => 2,
        'martie' => 3, 'mar' => 3, 'march' => 3,
        'aprilie' => 4, 'apr' => 4, 'april' => 4,
        'mai' => 5, 'may' => 5,
        'iunie' => 6, 'iun' => 6, 'june' => 6, 'jun' => 6,
        'iulie' => 7, 'iul' => 7, 'july' => 7, 'jul' => 7,
        'august' => 8, 'aug' => 8,
        'septembrie' => 9, 'sept' => 9, 'sep' => 9, 'september' => 9,
        'octombrie' => 10, 'oct' => 10, 'october' => 10,
        'noiembrie' => 11, 'nov' => 11, 'noi' => 11, 'november' => 11,
        'decembrie' => 12, 'dec' => 12, 'december' => 12,
    ];

    /** Words that only introduce the period and mean nothing once it is gone. */
    private const TRAILING_FILLERS = 'in perioada|pentru perioada|pe perioada|din perioada|aferent perioadei|aferenta perioadei|aferente perioadei|perioada|pentru luna|pe luna|din luna|aferent lunii|aferenta lunii|luna|lunii|de la|pana la|pina la|in|pe|pentru|din|aferent|aferenta|la|si|-';

    /**
     * @return array{key: string, name: string, periodFrom: ?\DateTimeImmutable, periodTo: ?\DateTimeImmutable}
     *   `key` identifies the item (lower case, no diacritics, no punctuation), `name` is the
     *   description to show, and the period is set when the text names one.
     */
    public static function parse(?string $description): array
    {
        $raw = trim((string) $description);
        $text = self::stripMarkup($raw);

        $dates = [];
        $text = (string) preg_replace_callback(
            '/(?<!\d)(?:(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4}|\d{2})|(\d{4})-(\d{2})-(\d{2}))(?!\d)/u',
            static function (array $m) use (&$dates): string {
                [$day, $month, $year] = ($m[4] ?? '') !== ''
                    ? [(int) $m[6], (int) $m[5], (int) $m[4]]
                    : [(int) $m[1], (int) $m[2], (int) $m[3]];
                if ($year < 100) {
                    // A two-digit year far in the future is a size or a ratio ("3/4/50"), not a date.
                    if ($year > 40) {
                        return $m[0];
                    }
                    $year += 2000;
                }
                if (!checkdate($month, $day, $year) || $year < 2000 || $year > 2100) {
                    return $m[0];
                }
                $dates[] = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));

                return ' ';
            },
            $text,
        );

        $months = [];
        $monthNames = implode('|', array_map('preg_quote', array_keys(self::MONTHS)));
        $text = (string) preg_replace_callback(
            '/(?<![\p{L}\p{N}])(' . $monthNames . ')\.?[\s\/-]*(20\d{2})(?!\d)/iu',
            static function (array $m) use (&$months): string {
                $months[] = [(int) $m[2], self::MONTHS[mb_strtolower($m[1])]];

                return ' ';
            },
            $text,
        );
        $text = (string) preg_replace_callback(
            '/(?<![\p{L}\p{N}.\/-])(0?[1-9]|1[0-2])[.\/-](20\d{2})(?![\p{N}.\/-])/u',
            static function (array $m) use (&$months): string {
                $months[] = [(int) $m[2], (int) $m[1]];

                return ' ';
            },
            $text,
        );

        [$from, $to] = self::period($dates, $months);

        $name = self::tidy($text);
        if ($name === '') {
            // The description was nothing but a period; keep the text so the line still has a name.
            $name = self::tidy(self::stripMarkup($raw));
        }

        return [
            'key' => self::fold($name),
            'name' => mb_substr($name, 0, 255),
            'periodFrom' => $from,
            'periodTo' => $to,
        ];
    }

    /**
     * Stable id of an item inside its scope. The scope keeps two suppliers' "Transport" apart and
     * the unit keeps a price per hour from being compared with a price per piece.
     *
     * @param string $scope 'out' for issued lines, the supplier's tax id (or its uuid) for received ones
     */
    public static function hash(string $companyId, string $scope, ?string $unit, string $key): string
    {
        return md5($companyId . '|' . mb_strtolower(trim($scope)) . '|' . mb_strtolower(trim((string) $unit)) . '|' . $key);
    }

    /** Scope of a line: every issued line shares one, received lines are kept per supplier. */
    public static function scope(?string $direction, ?string $senderCif, ?string $supplierId): string
    {
        if ($direction !== 'incoming') {
            return 'out';
        }
        $cif = preg_replace('/\D+/', '', (string) $senderCif);

        return 'in:' . ($cif !== '' && $cif !== null ? $cif : ($supplierId ?: '-'));
    }

    private static function stripMarkup(string $text): string
    {
        // Entities arrive whole ("&lt;br&gt;"), double-encoded, or with the ampersand lost ("lt;br gt;").
        $text = html_entity_decode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])lt;\s*\/?\s*[a-z]{1,6}\s*\/?\s*gt;/iu', ' ', $text);
        $text = (string) preg_replace('/<\s*\/?\s*[a-z][a-z0-9]*\b[^>]*>/iu', ' ', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}])(?:lt|gt|nbsp|amp|quot);/iu', ' ', $text);

        return str_replace("\u{00A0}", ' ', $text);
    }

    /** Collapses spaces and removes what the dropped period left dangling at the ends. */
    private static function tidy(string $text): string
    {
        $text = (string) preg_replace('/\(\s*\)|\[\s*\]/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        do {
            $before = $text;
            $text = (string) preg_replace('/[\s\-–—:;,.\/(|]+$/u', '', $text);
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])(?:' . self::TRAILING_FILLERS . ')$/iu', '', self::asciiTail($text));
            $text = trim($text);
        } while ($text !== $before && $text !== '');

        return trim((string) preg_replace('/^[\s\-–—:;,.\/)|]+/u', '', $text));
    }

    /**
     * The trailing-filler match is written without diacritics. Only the tail is compared, so the
     * text is returned unchanged unless its last word is a filler written with diacritics.
     */
    private static function asciiTail(string $text): string
    {
        if (!preg_match('/(\S+)$/u', $text, $m)) {
            return $text;
        }
        $folded = self::unaccent($m[1]);

        return $folded === $m[1] ? $text : mb_substr($text, 0, mb_strlen($text) - mb_strlen($m[1])) . $folded;
    }

    private static function fold(string $name): string
    {
        $key = mb_strtolower(self::unaccent($name));

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $key));
    }

    private static function unaccent(string $text): string
    {
        return strtr($text, [
            'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
            'Ă' => 'A', 'Â' => 'A', 'Î' => 'I', 'Ș' => 'S', 'Ş' => 'S', 'Ț' => 'T', 'Ţ' => 'T',
        ]);
    }

    /**
     * @param list<\DateTimeImmutable>   $dates
     * @param list<array{0: int, 1: int}> $months [year, month]
     *
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private static function period(array $dates, array $months): array
    {
        if (count($dates) >= 2) {
            [$a, $b] = [$dates[0], $dates[1]];

            return $a <= $b ? [$a, $b] : [$b, $a];
        }
        if ($months !== []) {
            $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $months[0][0], $months[0][1]));
            $last = $months[count($months) - 1];
            $end = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $last[0], $last[1])))->modify('last day of this month');

            return $first <= $end ? [$first, $end] : [$first, $first->modify('last day of this month')];
        }

        // One date alone does not say where the period starts or ends.
        return [null, null];
    }
}
