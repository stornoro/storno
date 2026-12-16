<?php

declare(strict_types=1);

namespace App\Service\Product;

/**
 * Decides whether two invoice line texts name the same product, from the texts alone.
 *
 * Suppliers write the billed period into the line ("... af. 01.07.2026 - 31.07.2026"), so one
 * subscription arrives under a new text every month. There is no list of lead-in words here,
 * because every company writes its lines differently. Instead:
 *
 * - matchKey() is the skeleton of a text: lower case, no diacritics, every run of digits
 *   replaced by "#", every month name by "@", punctuation kept. Two texts can only be the same
 *   product when their skeletons are equal (or one was cut short inside a trailing date).
 * - compare() lines the two texts up token by token. They are the same product only when every
 *   value that differs reads as a date: a day, a month, a year, a month name, a quarter. A
 *   differing contract number, serial number, size or quantity keeps them apart. A lone
 *   differing year is not enough ("Windows 2026" and "Windows 2027" stay two products).
 * - With LineHints from the invoice, dates equal to the line's period are the period for
 *   certain, and the other dates in the text (a contract date) must be equal.
 * - displayName() is the common text once the differing dates are removed.
 */
final class ProductNameNormalizer
{
    public const SAME = 'same';
    public const STRONG = 'strong';
    public const WEAK = 'weak';
    public const APART = 'apart';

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
    private const ROMAN = ['i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4];
    private const SEPARATORS = ['.', '/', '-'];
    /** Below this many letters outside the dates, a text is too short to group ("07.2026"). */
    private const MIN_STEM_LETTERS = 4;
    /** A text shorter than this is never read as a longer one cut short. */
    private const MIN_TRUNCATED_LENGTH = 20;
    private const KEY_LENGTH = 255;
    /**
     * Words that only introduce a period ("aferenta lunii", "in perioada", "pentru"). Dropped with
     * the period they announce, wherever it sits in the text. Compared without diacritics.
     */
    private const LEAD_IN = [
        'in', 'pe', 'pt', 'la', 'de', 'din', 'af', 'aferent', 'aferenta', 'aferente', 'pentru',
        'perioada', 'perioadei', 'luna', 'lunii', 'lunile', 'anul', 'anului', 'for', 'period', 'month',
    ];
    /** Dashes a supplier may write between two dates or as a separator; read as "-". */
    private const DASHES = ["\u{2013}" => '-', "\u{2014}" => '-'];

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /** The skeleton stored as match_key. */
    public function matchKey(string $text): string
    {
        return $this->analyze($text)['skeleton'];
    }

    /**
     * Skeletons of the shorter texts this one could have been cut to inside its trailing date.
     * A stored alias under one of these keys may be a truncated copy of this text.
     *
     * @return list<string>
     */
    public function prefixKeys(string $text): array
    {
        $a = $this->analyze($text);
        $tokens = $a['tokens'];
        $n = count($tokens);
        $keys = [];
        for ($j = $n - 2; $j >= 1; --$j) {
            $t = $tokens[$j];
            if ($t['t'] !== 'n' && !($t['t'] === 'p' && in_array($t['v'], self::SEPARATORS, true))) {
                break;
            }
            if ($this->cutInsideDate($tokens, $j) && mb_strlen($this->rawPrefix($tokens, $j + 1)) >= self::MIN_TRUNCATED_LENGTH) {
                $keys[] = $this->skeleton(array_slice($tokens, 0, $j + 1));
            }
        }

        return array_values(array_unique($keys));
    }

    /** True when the text ends inside a date and could be a longer text cut short. */
    public function mayBeTruncated(string $text): bool
    {
        $tokens = $this->analyze($text)['tokens'];
        $n = count($tokens);

        return $n >= 2 && mb_strlen(trim($text)) >= self::MIN_TRUNCATED_LENGTH && $this->cutInsideDate($tokens, $n - 1);
    }

    /** Same product: the texts are equal once normalised, or differ only by their period. */
    public function sameProduct(string $a, string $b, ?LineHints $hintsA = null, ?LineHints $hintsB = null): bool
    {
        return in_array($this->compare($a, $b, $hintsA, $hintsB), [self::SAME, self::STRONG], true);
    }

    /**
     * SAME: equal once normalised. STRONG: only the period differs. WEAK: only date-like values
     * differ but not enough to be sure (a lone year). APART: anything else.
     */
    public function compare(string $a, string $b, ?LineHints $hintsA = null, ?LineHints $hintsB = null): string
    {
        $x = $this->analyze($a, $hintsA);
        $y = $this->analyze($b, $hintsB);

        if ($x['skeleton'] !== $y['skeleton']) {
            // A text cut short inside its trailing date is compared as if it had the rest of the
            // other text's date; the hints of the cut text no longer describe it, so none are used.
            if (count($x['tokens']) < count($y['tokens']) && ($done = $this->completeTruncated($x['tokens'], $y['tokens'])) !== null) {
                $x = $this->analyze($done);
                $hintsA = null;
            } elseif (count($y['tokens']) < count($x['tokens']) && ($done = $this->completeTruncated($y['tokens'], $x['tokens'])) !== null) {
                $y = $this->analyze($done);
                $hintsB = null;
            } else {
                return self::APART;
            }
            if ($x['skeleton'] !== $y['skeleton']) {
                return self::APART;
            }
        }

        $diffs = [];
        foreach ($x['tokens'] as $i => $t) {
            if ($this->differs($t, $y['tokens'][$i], isset($x['roles'][$i]) && isset($y['roles'][$i]))) {
                $diffs[] = $i;
            }
        }
        if ($diffs === []) {
            return self::SAME;
        }
        if ($this->stemLetters($x) < self::MIN_STEM_LETTERS) {
            return self::APART;
        }

        $certain = false;
        $strong = false;
        foreach ($diffs as $i) {
            $periodX = $x['period'][$i] ?? false;
            $periodY = $y['period'][$i] ?? false;
            $roleX = $x['roles'][$i] ?? null;
            $roleY = $y['roles'][$i] ?? null;

            if (($periodX || $periodY) && ($periodX || $roleX !== null) && ($periodY || $roleY !== null)) {
                $certain = true;
                continue;
            }
            // The invoice gave a period and this date is not it: it is part of the name.
            if (($hintsA?->hasPeriod() && $roleX !== null) || ($hintsB?->hasPeriod() && $roleY !== null)) {
                return self::APART;
            }
            if ($roleX === null || $roleY === null || $roleX['role'] !== $roleY['role']) {
                return self::APART;
            }
            $unit = $x['units'][$roleX['unit']];
            if (in_array($roleX['role'], ['M', 'Q', 'P'], true) || in_array($unit['kind'], ['date', 'dm'], true)) {
                $strong = true;
            }
        }
        if (count($diffs) >= 2) {
            $strong = true;
        }

        return $certain || $strong ? self::STRONG : self::WEAK;
    }

    /**
     * The name a product grouping these texts gets: the first text with every date expression
     * that differs among them removed, then the separators and a short lead-in word left
     * dangling at the end ("af.", "pe") trimmed. One text alone is returned as it is.
     *
     * @param list<string> $names the newest text first
     */
    public function displayName(array $names, ?LineHints $hints = null): string
    {
        $names = array_values(array_filter(array_map(static fn ($n): string => trim((string) $n), $names), static fn (string $n): bool => $n !== ''));
        if ($names === []) {
            return '';
        }
        $first = $this->collapse($names[0]);
        if (count($names) === 1) {
            return mb_substr($first, 0, 255);
        }

        $base = $this->analyze($names[0], $hints);
        $remove = [];
        foreach (array_slice($names, 1) as $other) {
            $o = $this->analyze($other);
            if ($o['skeleton'] !== $base['skeleton']) {
                continue;
            }
            foreach ($base['tokens'] as $i => $t) {
                $dated = isset($base['roles'][$i]) && isset($o['roles'][$i]);
                if (isset($base['roles'][$i]) && $this->differs($t, $o['tokens'][$i], $dated)) {
                    $remove[$base['roles'][$i]['unit']] = true;
                }
            }
        }
        if ($remove === []) {
            return mb_substr($first, 0, 255);
        }

        $tokens = $base['tokens'];
        $drop = [];
        foreach (array_keys($remove) as $u) {
            for ($i = $base['units'][$u]['from']; $i <= $base['units'][$u]['to']; ++$i) {
                $drop[$i] = true;
            }
        }
        // A dash or slash between two removed dates goes with them ("01.11.2026 - 30.11.2026").
        foreach ($tokens as $i => $t) {
            if ($t['t'] === 'p' && in_array($t['v'], ['-', '/'], true) && isset($drop[$i - 1]) && isset($drop[$i + 1])) {
                $drop[$i] = true;
            }
        }
        // So do the words that only announced it, before it ("af.", "aferenta lunii", "in perioada").
        foreach (array_keys($drop) as $i) {
            if (isset($drop[$i - 1])) {
                continue;
            }
            $j = $i - 1;
            while ($j > 0) {
                if ($tokens[$j]['v'] === '.' && $j > 1 && $this->abbreviation($tokens[$j - 1])) {
                    $drop[$j] = $drop[$j - 1] = true;
                    $j -= 2;
                } elseif ($tokens[$j]['t'] === 'w' && in_array($tokens[$j]['v'], self::LEAD_IN, true)) {
                    $drop[$j] = true;
                    --$j;
                } else {
                    break;
                }
            }
        }

        $out = '';
        $removedAtEnd = false;
        foreach ($tokens as $i => $t) {
            if (isset($drop[$i])) {
                $removedAtEnd = true;
                continue;
            }
            $removedAtEnd = false;
            $out .= ($t['pre'] !== '' ? ' ' : '') . $t['raw'];
        }

        $name = $this->tidy($out, $removedAtEnd);
        if ($this->letters($name) < self::MIN_STEM_LETTERS) {
            return mb_substr($first, 0, 255);
        }

        return mb_substr($name, 0, 255);
    }

    // ------------------------------------------------------------------------------------------

    /**
     * @return array{tokens: list<array{t: string, v: string, raw: string, pre: string}>, skeleton: string,
     *   roles: array<int, array{role: string, unit: int}>, units: list<array{kind: string, from: int, to: int, y: ?int, m: ?int, d: ?int}>,
     *   period: array<int, bool>}
     */
    private function analyze(string $text, ?LineHints $hints = null): array
    {
        $cacheKey = $text . "\0" . ($hints ? ($hints->periodStart?->format('Y-m-d') . '|' . $hints->periodEnd?->format('Y-m-d') . '|' . $hints->contractReference) : '');
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }
        if (count($this->cache) > 5000) {
            $this->cache = [];
        }

        $tokens = $this->tokenize($text);
        [$roles, $units] = $this->roles($tokens);

        // A number equal to the contract reference is part of the name, never a date.
        $contract = $hints?->contractReference;
        if ($contract !== null && ctype_digit($contract)) {
            foreach ($tokens as $i => $t) {
                if ($t['t'] === 'n' && $t['v'] === $contract && isset($roles[$i])) {
                    $u = $roles[$i]['unit'];
                    foreach ($roles as $k => $r) {
                        if ($r['unit'] === $u) {
                            unset($roles[$k]);
                        }
                    }
                }
            }
        }

        $period = $hints?->hasPeriod() ? $this->markPeriod($tokens, $roles, $units, $hints) : [];

        return $this->cache[$cacheKey] = [
            'tokens' => $tokens,
            'skeleton' => $this->skeleton($tokens),
            'roles' => $roles,
            'units' => $units,
            'period' => $period,
        ];
    }

    /** @return list<array{t: string, v: string, raw: string, pre: string}> */
    private function tokenize(string $text): array
    {
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
        $text = str_replace("\u{00A0}", ' ', $text);
        preg_match_all('/\p{L}[\p{L}\p{M}]*|[0-9]+|\s+|[^\p{L}0-9\s]/u', trim($text), $m);

        $tokens = [];
        $pre = '';
        foreach ($m[0] as $piece) {
            if (trim($piece) === '' ) {
                $pre .= $piece;
                continue;
            }
            if (ctype_digit($piece)) {
                $tokens[] = ['t' => 'n', 'v' => $piece, 'raw' => $piece, 'pre' => $pre];
            } elseif (preg_match('/^\p{L}/u', $piece)) {
                $tokens[] = ['t' => 'w', 'v' => $this->fold($piece), 'raw' => $piece, 'pre' => $pre];
            } else {
                // An en or em dash is compared as "-" but kept as written in the display name.
                $tokens[] = ['t' => 'p', 'v' => self::DASHES[$piece] ?? $piece, 'raw' => $piece, 'pre' => $pre];
            }
            $pre = '';
        }

        $n = count($tokens);
        foreach ($tokens as $i => $t) {
            if ($t['t'] !== 'w') {
                continue;
            }
            if (isset(self::MONTHS[$t['v']])) {
                // Short forms are also ordinary words ("mai" is "more", "noi" is "we"): they count
                // as a month only next to a number.
                // "13/Mar/26" counts too: a separator may stand between the number and the month.
                $nextNumber = ($tokens[$i + 1]['t'] ?? '') === 'n'
                    || (in_array($tokens[$i + 1]['v'] ?? '', self::SEPARATORS, true) && ($tokens[$i + 2]['t'] ?? '') === 'n');
                $prevNumber = ($tokens[$i - 1]['t'] ?? '') === 'n'
                    || (in_array($tokens[$i - 1]['v'] ?? '', ['/', '-'], true) && ($tokens[$i - 2]['t'] ?? '') === 'n');
                if (mb_strlen($t['v']) > 4 || $nextNumber || $prevNumber) {
                    $tokens[$i]['t'] = 'm';
                    $tokens[$i]['v'] = (string) self::MONTHS[$t['v']];
                }
            } elseif (isset(self::ROMAN[$t['v']]) && $i + 1 < $n && $tokens[$i + 1]['t'] === 'n' && $tokens[$i + 1]['pre'] !== '' && $this->isYear4($tokens[$i + 1]['v'])) {
                // "sem. II 2026", "trim. III 2026": the numeral is a number next to a year.
                $tokens[$i]['t'] = 'n';
                $tokens[$i]['v'] = (string) self::ROMAN[$t['v']];
            }
        }

        return $tokens;
    }

    /** @param list<array{t: string, v: string, raw: string, pre: string}> $tokens */
    private function skeleton(array $tokens): string
    {
        $out = '';
        foreach ($tokens as $i => $t) {
            if ($i > 0 && $t['pre'] !== '' && $t['t'] !== 'p' && $tokens[$i - 1]['t'] !== 'p') {
                $out .= ' ';
            }
            $out .= match ($t['t']) {
                'n' => '#',
                'm' => '@',
                default => $t['v'],
            };
        }

        return mb_substr($out, 0, self::KEY_LENGTH);
    }

    /**
     * Finds the date expressions in a text. Each one is a unit (the tokens from..to) and each
     * of its numbers or month names gets a role: D day, M month, Y year, Q quarter or half.
     *
     * @param list<array{t: string, v: string, raw: string, pre: string}> $tokens
     *
     * @return array{0: array<int, array{role: string, unit: int}>, 1: list<array{kind: string, from: int, to: int, y: ?int, m: ?int, d: ?int}>}
     */
    private function roles(array $tokens): array
    {
        $roles = [];
        $units = [];
        $n = count($tokens);

        // Numbers joined by . / - form a chain ("01.07.2026 - 31.07.2026" is one chain).
        $i = 0;
        while ($i < $n) {
            if ($tokens[$i]['t'] !== 'n') {
                ++$i;
                continue;
            }
            $idx = [$i];
            $seps = [];
            $j = $i;
            while ($j + 2 < $n && $tokens[$j + 1]['t'] === 'p' && in_array($tokens[$j + 1]['v'], self::SEPARATORS, true) && $tokens[$j + 2]['t'] === 'n') {
                $seps[] = $tokens[$j + 1]['v'];
                $idx[] = $j + 2;
                $j += 2;
            }
            $this->parseChain($tokens, $idx, $seps, $roles, $units);
            $i = $j + 1;
        }

        // Month names, with the year after them and the day before them.
        foreach ($tokens as $k => $t) {
            if ($t['t'] !== 'm') {
                continue;
            }
            $from = $k;
            $to = $k;
            $year = null;
            $day = null;
            $j = $k + 1;
            if (($tokens[$j]['t'] ?? '') === 'p' && in_array($tokens[$j]['v'], ['.', '/', '-', ','], true)) {
                ++$j;
            }
            if (($tokens[$j]['t'] ?? '') === 'n' && $this->freeOrLoneYear($j, $roles, $units) && ($this->isYear4($tokens[$j]['v']) || strlen($tokens[$j]['v']) === 2)) {
                $year = $j;
                $to = $j;
            }
            if ($k > 0 && $tokens[$k - 1]['t'] === 'n' && !isset($roles[$k - 1]) && $this->isDay($tokens[$k - 1]['v'])) {
                $day = $k - 1;
                $from = $k - 1;
            } elseif ($k > 1 && in_array($tokens[$k - 1]['v'], ['/', '-'], true) && $tokens[$k - 2]['t'] === 'n' && !isset($roles[$k - 2]) && $this->isDay($tokens[$k - 2]['v'])) {
                // "13/Mar/26"
                $day = $k - 2;
                $from = $k - 2;
            }
            $u = count($units);
            $units[] = ['kind' => $day !== null && $year !== null ? 'date' : 'month', 'from' => $from, 'to' => $to, 'y' => $year !== null ? $this->fullYear($tokens[$year]['v']) : null, 'm' => (int) $t['v'], 'd' => $day !== null ? (int) $tokens[$day]['v'] : null];
            $roles[$k] = ['role' => 'M', 'unit' => $u];
            if ($year !== null) {
                $roles[$year] = ['role' => 'Y', 'unit' => $u];
            }
            if ($day !== null) {
                $roles[$day] = ['role' => 'D', 'unit' => $u];
            }
        }

        // A quarter or half-year number right before a year: "T3 2026", "trim. III 2026".
        foreach ($tokens as $q => $t) {
            $j = $q + 1;
            if ($t['t'] !== 'n' || isset($roles[$q]) || strlen($t['v']) !== 1 || (int) $t['v'] < 1 || (int) $t['v'] > 4) {
                continue;
            }
            if (($tokens[$j]['t'] ?? '') !== 'n' || $tokens[$j]['pre'] === '' || !$this->isYear4($tokens[$j]['v']) || !$this->freeOrLoneYear($j, $roles, $units)) {
                continue;
            }
            $from = $q;
            if ($q > 0 && $t['pre'] === '' && $tokens[$q - 1]['t'] === 'w' && mb_strlen($tokens[$q - 1]['v']) <= 2) {
                $from = $q - 1;
            }
            $u = count($units);
            $units[] = ['kind' => 'quarter', 'from' => $from, 'to' => $j, 'y' => (int) $tokens[$j]['v'], 'm' => null, 'd' => (int) $t['v']];
            $roles[$q] = ['role' => 'Q', 'unit' => $u];
            $roles[$j] = ['role' => 'Y', 'unit' => $u];
        }

        // A date right after a document number is part of the reference, not a period:
        // "contract nr. 1 / 10.01.2025", "cf. 4000000001 din 15.03.2023". It must be equal in
        // both texts, so its tokens lose their date roles.
        foreach ($units as $u => $unit) {
            $f = $unit['from'];
            $by = $tokens[$f - 1] ?? null;
            $number = $tokens[$f - 2] ?? null;
            if ($by === null || $number === null || $number['t'] !== 'n' || isset($roles[$f - 2])) {
                continue;
            }
            if (($by['t'] === 'p' && $by['v'] === '/') || ($by['t'] === 'w' && $by['v'] === 'din')) {
                foreach ($roles as $k => $r) {
                    if ($r['unit'] === $u) {
                        unset($roles[$k]);
                    }
                }
            }
        }

        return [$roles, $units];
    }

    /**
     * @param list<int>    $idx  token positions of the chain's numbers
     * @param list<string> $seps separators between them
     */
    private function parseChain(array $tokens, array $idx, array $seps, array &$roles, array &$units): void
    {
        $v = array_map(static fn (int $p): string => $tokens[$p]['v'], $idx);
        $m = count($idx);
        $k = 0;
        $add = static function (string $kind, array $positions, array $names, ?int $y, ?int $mo, ?int $d) use (&$roles, &$units, $idx): void {
            $u = count($units);
            $units[] = ['kind' => $kind, 'from' => $idx[$positions[0]], 'to' => $idx[$positions[count($positions) - 1]], 'y' => $y, 'm' => $mo, 'd' => $d];
            foreach ($positions as $n => $p) {
                $roles[$idx[$p]] = ['role' => $names[$n], 'unit' => $u];
            }
        };

        while ($k < $m) {
            if ($k + 2 < $m && $seps[$k] === $seps[$k + 1] && $this->isDay($v[$k]) && $this->isMonth($v[$k + 1]) && $this->isYear($v[$k + 2])) {
                $add('date', [$k, $k + 1, $k + 2], ['D', 'M', 'Y'], $this->fullYear($v[$k + 2]), (int) $v[$k + 1], (int) $v[$k]);
                $k += 3;
                continue;
            }
            if ($k + 2 < $m && $seps[$k] === '-' && $seps[$k + 1] === '-' && $this->isYear4($v[$k]) && $this->isMonth($v[$k + 1]) && $this->isDay($v[$k + 2])) {
                $add('date', [$k, $k + 1, $k + 2], ['Y', 'M', 'D'], (int) $v[$k], (int) $v[$k + 1], (int) $v[$k + 2]);
                $k += 3;
                continue;
            }
            // "1.07-31.07.2026": a day and month opening a range that ends on a full date.
            if ($k + 4 < $m && in_array($seps[$k], ['.', '/'], true) && $seps[$k + 1] === '-' && $seps[$k + 2] === $seps[$k + 3]
                && $this->isDay($v[$k]) && $this->isMonth($v[$k + 1]) && $this->isDay($v[$k + 2]) && $this->isMonth($v[$k + 3]) && $this->isYear($v[$k + 4])) {
                $add('dm', [$k, $k + 1], ['D', 'M'], $this->fullYear($v[$k + 4]), (int) $v[$k + 1], (int) $v[$k]);
                $k += 2;
                continue;
            }
            if ($k + 1 < $m && $this->isMonth($v[$k]) && $this->isYear4($v[$k + 1])) {
                $add('my', [$k, $k + 1], ['M', 'Y'], (int) $v[$k + 1], (int) $v[$k], null);
                $k += 2;
                continue;
            }
            if ($this->isYear4($v[$k])) {
                $add('year', [$k], ['Y'], (int) $v[$k], null, null);
            }
            ++$k;
        }
    }

    /**
     * Marks the tokens that are the invoice's period: a date equal to its start or end, a month
     * or month and year it covers, and a date cut short at the end of the text that begins like
     * the start or end date.
     *
     * @return array<int, bool>
     */
    private function markPeriod(array $tokens, array $roles, array $units, LineHints $hints): array
    {
        $dates = array_values(array_filter([$hints->periodStart, $hints->periodEnd]));
        $period = [];
        $usedUnits = [];
        foreach ($roles as $r) {
            $usedUnits[$r['unit']] = true;
        }
        $mark = static function (int $from, int $to) use (&$period): void {
            for ($i = $from; $i <= $to; ++$i) {
                $period[$i] = true;
            }
        };

        foreach ($units as $u => $unit) {
            if (!isset($usedUnits[$u])) {
                continue; // dropped because it is the contract number
            }
            foreach ($dates as $date) {
                $y = (int) $date->format('Y');
                $mo = (int) $date->format('n');
                $d = (int) $date->format('j');
                $hit = match ($unit['kind']) {
                    'date' => $unit['y'] === $y && $unit['m'] === $mo && $unit['d'] === $d,
                    'dm' => $unit['m'] === $mo && $unit['d'] === $d,
                    'my' => $unit['y'] === $y && $unit['m'] === $mo,
                    'month' => $unit['m'] === $mo && ($unit['y'] === null || $unit['y'] === $y) && ($unit['d'] === null || $unit['d'] === $d),
                    'quarter' => $unit['y'] === $y && $this->coversQuarter($hints, $y, (int) $unit['d']),
                    'year' => $unit['y'] === $y && $this->coversYear($hints, $y),
                    default => false,
                };
                if ($hit) {
                    $mark($unit['from'], $unit['to']);
                    break;
                }
            }
        }

        // A date cut by truncation at the end of the text: "af. 01.01.202".
        $n = count($tokens);
        if ($n > 0 && in_array($tokens[$n - 1]['t'], ['n', 'p'], true) && !isset($period[$n - 1])) {
            $formats = [];
            foreach ($dates as $date) {
                foreach (['d.m.Y', 'j.n.Y', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'Y-m-d'] as $f) {
                    $formats[] = $date->format($f);
                }
            }
            for ($s = $n - 1; $s >= 0; --$s) {
                if (!in_array($tokens[$s]['t'], ['n', 'p'], true) || isset($period[$s])) {
                    break;
                }
                if ($tokens[$s]['t'] !== 'n' || ($s > 0 && $tokens[$s - 1]['t'] === 'p' && in_array($tokens[$s - 1]['v'], self::SEPARATORS, true) && ($tokens[$s - 2]['t'] ?? '') === 'n' && !isset($period[$s - 2]))) {
                    continue; // not the first number of the cut date
                }
                $raw = '';
                for ($i = $s; $i < $n; ++$i) {
                    $raw .= $tokens[$i]['raw'];
                }
                if (strlen($raw) >= 4) {
                    foreach ($formats as $full) {
                        if (strlen($raw) < strlen($full) && str_starts_with($full, $raw)) {
                            $mark($s, $n - 1);
                            break 2;
                        }
                    }
                }
                break;
            }
        }

        return $period;
    }

    private function coversQuarter(LineHints $h, int $year, int $q): bool
    {
        if ($h->periodStart === null || $h->periodEnd === null) {
            return false;
        }
        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, ($q - 1) * 3 + 1));

        return $h->periodStart >= $first && $h->periodEnd <= $first->modify('+3 months -1 day');
    }

    private function coversYear(LineHints $h, int $year): bool
    {
        return $h->periodStart?->format('Y-m-d') === sprintf('%04d-01-01', $year) && $h->periodEnd?->format('Y-m-d') === sprintf('%04d-12-31', $year);
    }

    /** The year at $j belongs to nobody yet, or only to itself (a lone year another expression can take). */
    private function freeOrLoneYear(int $j, array &$roles, array $units): bool
    {
        if (!isset($roles[$j])) {
            return true;
        }
        if ($units[$roles[$j]['unit']]['kind'] === 'year') {
            unset($roles[$j]);

            return true;
        }

        return false;
    }

    /**
     * When $short ends inside a date that $long continues ("af. 01.01.202" against
     * "af. 01.10.2026 - 31.10.2026"), returns $short with the rest of $long's date appended.
     */
    private function completeTruncated(array $short, array $long): ?string
    {
        $n = count($short);
        if ($n < 2 || mb_strlen($this->rawPrefix($short, $n)) < self::MIN_TRUNCATED_LENGTH || !$this->cutInsideDate($short, $n - 1)) {
            return null;
        }
        for ($i = 0; $i < $n - 1; ++$i) {
            if ($short[$i]['t'] !== $long[$i]['t'] || (in_array($short[$i]['t'], ['w', 'p'], true) && $short[$i]['v'] !== $long[$i]['v'])
                || ($i > 0 && ($short[$i]['pre'] === '') !== ($long[$i]['pre'] === ''))) {
                return null;
            }
        }
        $last = $short[$n - 1];
        $match = $long[$n - 1];
        if ($last['t'] === 'n') {
            if ($match['t'] !== 'n' || !str_starts_with($match['v'], $last['v'])) {
                return null;
            }
        } elseif ($match['t'] !== 'p' || $match['v'] !== $last['v']) {
            return null;
        }
        for ($i = $n; $i < count($long); ++$i) {
            if (!in_array($long[$i]['t'], ['n', 'p'], true)) {
                return null;
            }
        }

        $text = $this->rawPrefix($short, $n - 1);
        for ($i = $n - 1; $i < count($long); ++$i) {
            $text .= $long[$i]['pre'] . $long[$i]['raw'];
        }

        return $text;
    }

    /** The token at $j is inside a date: a number after a separator, or a separator after a number. */
    private function cutInsideDate(array $tokens, int $j): bool
    {
        $t = $tokens[$j];
        $prev = $tokens[$j - 1] ?? null;
        if ($prev === null) {
            return false;
        }
        if ($t['t'] === 'n') {
            return $prev['t'] === 'p' && in_array($prev['v'], self::SEPARATORS, true) && ($tokens[$j - 2]['t'] ?? '') === 'n';
        }

        return $t['t'] === 'p' && in_array($t['v'], self::SEPARATORS, true) && $prev['t'] === 'n';
    }

    private function rawPrefix(array $tokens, int $count): string
    {
        $out = '';
        for ($i = 0; $i < $count; ++$i) {
            $out .= $tokens[$i]['pre'] . $tokens[$i]['raw'];
        }

        return $out;
    }

    private function differs(array $a, array $b, bool $dated): bool
    {
        if ($a['t'] === 'n' && $b['t'] === 'n' && $dated) {
            return (int) $a['v'] !== (int) $b['v'];
        }

        return $a['v'] !== $b['v'];
    }

    /** Letters outside the date expressions. */
    private function stemLetters(array $analysis): int
    {
        $count = 0;
        foreach ($analysis['tokens'] as $i => $t) {
            if ($t['t'] === 'w' && !isset($analysis['roles'][$i])) {
                $inUnit = false;
                foreach ($analysis['units'] as $u) {
                    if ($i >= $u['from'] && $i <= $u['to']) {
                        $inUnit = true;
                        break;
                    }
                }
                if (!$inUnit) {
                    $count += mb_strlen($t['v']);
                }
            }
        }

        return $count;
    }

    private function tidy(string $text, bool $cutAtEnd): string
    {
        // Line breaks left by the supplier's HTML: "lt;br gt;", "&lt;br&gt;", "<br/>".
        $text = (string) preg_replace('/(?:&lt;|<|(?<![\p{L}\p{N}])lt;)\s*\/?\s*br\s*\/?\s*(?:&gt;|>|gt;)?/iu', ' ', $text);
        // Brackets left holding only separators or the words that announced a removed period.
        $text = (string) preg_replace_callback('/\(([^()]*)\)|\[([^\[\]]*)\]/u', function (array $m): string {
            $inside = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            $words = preg_split('/[\s\-:;,.\/|\x{2013}\x{2014}]+/u', $inside, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($words as $word) {
                if (!in_array($this->fold($word), self::LEAD_IN, true)) {
                    return $m[0];
                }
            }

            return ' ';
        }, $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        for ($round = 0; $round < 4; ++$round) {
            $before = $text;
            $text = (string) preg_replace('/[\s\-:;,\/(|\x{2013}\x{2014}]+$/u', '', $text);
            if ($cutAtEnd) {
                // A lower-case abbreviation or a lead-in word left last once the date is gone only
                // introduced it ("af.", "pt.", "in perioada"). The first word always stays.
                if (preg_match('/^(.*\S)\s+\p{Ll}{1,6}\.$/u', $text, $m)
                    || (preg_match('/^(.*\S)\s+(\p{L}+)$/u', $text, $m) && in_array($this->fold($m[2]), self::LEAD_IN, true))) {
                    $text = $m[1];
                }
            }
            $text = trim($text);
            if ($text === $before) {
                break;
            }
        }

        return trim((string) preg_replace('/^[\s\-:;,.\/)|\x{2013}\x{2014}]+/u', '', $text));
    }

    /** A lower-case abbreviation of up to six letters ("af", "pt", "trim"), followed by a dot in the text. */
    private function abbreviation(array $token): bool
    {
        return $token['t'] === 'w' && mb_strlen($token['raw']) <= 6 && $token['raw'] === mb_strtolower($token['raw']);
    }

    /** Equal once case, diacritics and spacing are ignored. */
    public function sameText(string $a, string $b): bool
    {
        return $this->fold($this->collapse($a)) === $this->fold($this->collapse($b));
    }

    private function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function letters(string $text): int
    {
        return (int) preg_match_all('/\p{L}/u', $text);
    }

    private function fold(string $word): string
    {
        $word = class_exists(\Normalizer::class) ? (\Normalizer::normalize($word, \Normalizer::FORM_D) ?: $word) : $word;

        return mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', $word));
    }

    private function isDay(string $v): bool
    {
        return strlen($v) <= 2 && (int) $v >= 1 && (int) $v <= 31;
    }

    private function isMonth(string $v): bool
    {
        return strlen($v) <= 2 && (int) $v >= 1 && (int) $v <= 12;
    }

    private function isYear4(string $v): bool
    {
        return strlen($v) === 4 && (int) $v >= 1990 && (int) $v <= 2099;
    }

    /** A four-digit year, or two digits closing a full date ("01.07.26"). */
    private function isYear(string $v): bool
    {
        return $this->isYear4($v) || (strlen($v) === 2 && (int) $v <= 60);
    }

    private function fullYear(string $v): int
    {
        return strlen($v) === 2 ? 2000 + (int) $v : (int) $v;
    }
}
