<?php

namespace App\Service;

use App\Entity\Invoice;
use App\Service\Cache\CompanyStatsCache;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ExchangeRateService
{
    /** BNR serves its rate files from curs.bnr.ro; www.bnr.ro answers those paths with its home page. */
    private const BNR_URL = 'https://curs.bnr.ro/nbrfxrates.xml';
    private const BNR_YEAR_URL = 'https://curs.bnr.ro/files/xml/years/nbrfxrates%d.xml';
    private const LAST_GOOD_KEY = 'bnr_exchange_rates_last_good';
    private const LAST_GOOD_TTL = 86400 * 365; // ~1 year — effectively persistent
    private const FRESH_TTL = 86400; // 24h cache for successful fetches
    private const STALE_RETRY_TTL = 600; // 10min retry window when serving fallback / empty
    private const FAILURE_NOTIFICATION_TTL = 86400; // dedupe critical warning to once per day
    private const ECB_URL = 'https://data-api.ecb.europa.eu/service/data/EXR/D.%s.EUR.SP00.A';
    private const VALID_ON_MAX_GAP_DAYS = 7; // longest pause between two BNR publications the fallback accepts
    private const DOWN_RETRY_SECONDS = 60; // a source that does not answer is skipped this long, so a batch does not wait on every day
    private const DOCUMENT_RATE_MAX_DEVIATION = 0.05; // a supplier's own rate further than this from the official one is an error in the document
    private const ECB_WINDOW_DAYS = 7; // publication gap the dated lookup bridges (weekends, holidays)

    /**
     * Whole-company aggregates live until the company's next write moves the cache version; the
     * TTL only bounds writes that bypass the ORM.
     */
    private const STATS_TTL = 600;

    /** @var array{key: string, days: array<string, array<string, array{value: float, multiplier: int}>>}|null last yearly BNR file read */
    private ?array $bnrYear = null;

    /** @var array<string, float> rates of days that have begun, by "currency@day"; they never change */
    private array $ratesValidOn = [];

    /** @var array<string, int> when to ask a rate source again after it did not answer, by source */
    private array $downUntil = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly CacheItemPoolInterface $cachePool,
        private readonly LoggerInterface $logger,
        private readonly ?CompanyStatsCache $statsCache = null,
    ) {}

    /**
     * Get all BNR exchange rates for today.
     *
     * Tries today's cache first (24h TTL). On a fresh fetch failure, falls back
     * to the last successful response (cached separately with a year-long TTL).
     * Only returns an empty result if BNR has been broken AND we have no prior
     * cached rates at all (e.g. brand-new install during an outage).
     *
     * @return array{date: string, rates: array<string, array{value: float, multiplier: int}>, stale?: bool}
     */
    public function getRates(): array
    {
        $cacheKey = 'bnr_exchange_rates_' . date('Y-m-d');

        return $this->cache->get($cacheKey, function (ItemInterface $item) {
            $fresh = $this->fetchFromBnr();
            if ($fresh !== null) {
                // Successful fetch — cache for 24h (BNR publishes daily).
                $item->expiresAfter(self::FRESH_TTL);
                $this->storeLastGood($fresh);
                return $fresh;
            }

            // Anything below is a degraded result. Use a short TTL so the
            // next request retries the upstream — otherwise an empty / stale
            // result locks in for 24h and persists past the underlying outage.
            $item->expiresAfter(self::STALE_RETRY_TTL);

            // Fresh fetch failed — try the last known good rates.
            $stale = $this->loadLastGood();
            if ($stale !== null) {
                $this->logger->warning('[BNR] Using stale rates from {date}', [
                    'date' => $stale['date'],
                ]);
                $this->logFailureOnce('BNR upstream unreachable; serving cached rates from ' . $stale['date']);
                return $stale + ['stale' => true];
            }

            // No fresh, no stale — degrade gracefully so callers don't 500.
            $this->logger->critical('[BNR] No exchange rates available (fresh + last-good both missing)');
            $this->logFailureOnce('BNR upstream unreachable AND no cached rates available — currency conversions disabled');
            return ['date' => date('Y-m-d'), 'rates' => [], 'stale' => true];
        });
    }

    /**
     * Get exchange rate for a specific currency (relative to RON).
     * Returns null if currency not found.
     */
    public function getRate(string $currency): ?float
    {
        $currency = strtoupper($currency);

        if ($currency === 'RON') {
            return 1.0;
        }

        $data = $this->getRates();
        $rate = $data['rates'][$currency] ?? null;

        if (!$rate) {
            return null;
        }

        return $rate['value'] / $rate['multiplier'];
    }

    /**
     * ECB reference rate of a currency against RON on a given day.
     *
     * The ECB publishes reference rates (1 EUR = x units of each currency) on every TARGET
     * business day; a currency's rate in RON is RON/EUR ÷ currency/EUR of the same day. Looks
     * for the rate published on $date and, when there is none (weekend, holiday), the most
     * recent earlier publication — or, with $nextPublished, the first later one within a week
     * (the rule of the OSS return: the last day of the quarter or the next publication day).
     * Windows entirely in the past are immutable and cached for a year; a window reaching
     * today is retried after an hour. Null for dates in the future and when the ECB is
     * unreachable, so callers fall back to the live BNR rate.
     *
     * @return array{rate: float, date: string}|null
     */
    public function getRateForDate(string $currency, \DateTimeInterface $date, bool $nextPublished = false): ?array
    {
        $currency = strtoupper($currency);
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        if ($currency === 'RON') {
            return ['rate' => 1.0, 'date' => $day->format('Y-m-d')];
        }
        $today = new \DateTimeImmutable('today');
        if ($day > $today) {
            return null;
        }
        $start = $nextPublished ? $day : $day->modify('-' . self::ECB_WINDOW_DAYS . ' days');
        $end = $nextPublished ? min($day->modify('+' . self::ECB_WINDOW_DAYS . ' days'), $today) : $day;
        $series = $currency === 'EUR' ? ['RON'] : ['RON', $currency];

        $table = $this->fetchEcbWindow($series, $start, $end);
        if ($table === null) {
            return null;
        }
        $dates = array_keys($table['RON'] ?? []);
        if ($currency !== 'EUR') {
            $dates = array_values(array_intersect($dates, array_keys($table[$currency] ?? [])));
        }
        sort($dates);
        $target = $day->format('Y-m-d');
        $picked = null;
        foreach ($dates as $d) {
            if ($nextPublished ? $d >= $target : $d <= $target) {
                $picked = $d;
                if ($nextPublished) {
                    break;
                }
            }
        }
        if ($picked === null) {
            return null;
        }
        $rate = $currency === 'EUR' ? $table['RON'][$picked] : $table['RON'][$picked] / $table[$currency][$picked];

        return ['rate' => round($rate, 6), 'date' => $picked];
    }

    /**
     * The BNR rates that apply to an operation dated $day: the last ones published before that day.
     *
     * Codul fiscal art. 290 alin. (2) asks for the last rate BNR communicated, valid on the day the
     * VAT becomes chargeable. Norme metodologice pct. 35 alin. (1) defines it as the rate
     * communicated the day before. The rate BNR publishes on $day, around 13:00, is for the next day.
     *
     * @return array{date: string, rates: array<string, array{value: float, multiplier: int}>}|null
     */
    public function getRatesValidOn(\DateTimeInterface $day): ?array
    {
        $target = $day->format('Y-m-d');
        $year = (int) $day->format('Y');

        return $this->cache->get('bnr_rates_valid_on_' . $target, function (ItemInterface $item) use ($target, $year): ?array {
            foreach ([$year, $year - 1] as $y) { // the first days of January use a December publication
                $days = $this->bnrDaysOfYear($y);
                if ($days === null) {
                    break;
                }
                $earlier = array_filter(array_keys($days), static fn (string $date): bool => $date < $target);
                if ($earlier !== []) {
                    $date = max($earlier);
                    // For a day that has begun, nothing published later can change the answer.
                    $item->expiresAfter($target <= date('Y-m-d') ? self::LAST_GOOD_TTL : self::STALE_RETRY_TTL);

                    return ['date' => $date, 'rates' => $days[$date]];
                }
            }
            $item->expiresAfter(self::STALE_RETRY_TTL);

            return null;
        });
    }

    /**
     * RON per unit of $currency for an operation dated $day, see getRatesValidOn(). When BNR's
     * yearly file is unavailable: the cached daily rates if they were published before $day, then
     * the ECB rate of the previous day, which art. 290 alin. (2) accepts as well. Null when no
     * source answers. Never throws.
     */
    public function getRateValidOn(string $currency, \DateTimeInterface $day): ?float
    {
        $currency = strtoupper($currency);
        if ($currency === 'RON') {
            return 1.0;
        }
        $day = \DateTimeImmutable::createFromInterface($day)->setTime(0, 0);
        $key = $currency . '@' . $day->format('Y-m-d');
        if (isset($this->ratesValidOn[$key])) {
            return $this->ratesValidOn[$key];
        }

        try {
            $rate = $this->getRatesValidOn($day)['rates'][$currency] ?? null;
            if ($rate !== null && $day->format('Y-m-d') <= date('Y-m-d')) {
                return $this->ratesValidOn[$key] = $rate['value'] / $rate['multiplier'];
            }
            if ($rate === null) {
                $daily = $this->getRates();
                $oldest = $day->modify('-' . self::VALID_ON_MAX_GAP_DAYS . ' days')->format('Y-m-d');
                if ($daily['date'] < $day->format('Y-m-d') && $daily['date'] >= $oldest) {
                    $rate = $daily['rates'][$currency] ?? null;
                }
            }
            if ($rate !== null) {
                return $rate['value'] / $rate['multiplier'];
            }

            return $this->getRateForDate($currency, $day->modify('-1 day'))['rate'] ?? null;
        } catch (\Throwable $e) {
            $this->logger->error('[BNR] No rate for {currency} on {day}', [
                'currency' => $currency,
                'day' => $day->format('Y-m-d'),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The exchange rate of an invoice, with the 4 decimals the invoice stores: the rate stored on
     * it, otherwise the one valid on its tax date. A storno reverses the lei amounts of the
     * original, so it takes the original's rate. Null for RON and when no source answers.
     */
    public function getInvoiceRate(Invoice $invoice): ?string
    {
        $currency = strtoupper($invoice->getCurrency());
        if ($currency === 'RON') {
            return null;
        }
        if ((float) $invoice->getExchangeRate() > 0.0) {
            return $invoice->getExchangeRate(); // before the original is loaded from the database
        }
        $parent = $invoice->getParentDocument();
        $sources = $parent !== null && strtoupper($parent->getCurrency()) === $currency ? [$invoice, $parent] : [$invoice];
        foreach ($sources as $source) {
            if ((float) $source->getExchangeRate() > 0.0) {
                return $source->getExchangeRate();
            }
        }
        $rate = $this->getRateValidOn($currency, self::taxDate(end($sources)));

        return $rate !== null ? number_format($rate, 4, '.', '') : null;
    }

    /**
     * The rate of a received document that states its VAT both in its own currency and in lei.
     * The supplier's amounts win over the rate valid on $day, with two exceptions: when that rate
     * gives the same lei amount it is returned, because it has no rounding error, and when the
     * document is more than 5% away from it the document is wrong (often the same number in both
     * currencies). Null when there is no rate to compare with.
     */
    public function getDocumentRate(string $currency, \DateTimeInterface $day, string $vat, string $vatInLei): ?string
    {
        $dated = $this->getRateValidOn($currency, $day);
        if ($dated === null) {
            return null;
        }
        $implied = (float) $vat !== 0.0 ? (float) $vatInLei / (float) $vat : 0.0;
        if ($implied <= 0.0
            || abs((float) $vat * $dated - (float) $vatInLei) <= 0.02
            || abs($implied / $dated - 1) > self::DOCUMENT_RATE_MAX_DEVIATION
        ) {
            $implied = $dated;
        }

        return number_format($implied, 4, '.', '');
    }

    /**
     * The day VAT becomes chargeable as far as the invoice tells: the tax point date when the goods
     * or services came before the invoice, otherwise the issue date.
     */
    public static function taxDate(Invoice $invoice): \DateTimeInterface
    {
        $issued = $invoice->getIssueDate() ?? new \DateTimeImmutable('today');
        $taxPoint = $invoice->getTaxPointDate();

        return $taxPoint !== null && $taxPoint < $issued ? $taxPoint : $issued;
    }

    /**
     * Every publication of a year from BNR's yearly file, by day. Only the last file read stays in
     * memory, so a batch of invoices with different dates downloads it once.
     *
     * @return array<string, array<string, array{value: float, multiplier: int}>>|null
     */
    private function bnrDaysOfYear(int $year): ?array
    {
        $key = $year . '@' . date('Y-m-d');
        if (($this->bnrYear['key'] ?? null) === $key) {
            return $this->bnrYear['days'];
        }
        if (($this->downUntil[$key] ?? 0) > time()) {
            return null;
        }
        try {
            $response = $this->httpClient->request('GET', sprintf(self::BNR_YEAR_URL, $year), [
                'timeout' => 5,
                'max_duration' => 10,
                'verify_peer' => false,
                'verify_host' => false,
            ]);
            $xml = new \SimpleXMLElement($response->getContent());
        } catch (\Throwable $e) {
            $this->downUntil[$key] = time() + self::DOWN_RETRY_SECONDS;
            $this->logger->error('[BNR] Failed to load the yearly exchange rates', ['year' => $year, 'error' => $e->getMessage()]);

            return null;
        }

        $days = [];
        foreach ($xml->Body->Cube as $cube) {
            foreach ($cube->children() as $rate) {
                if ((float) $rate > 0.0) {
                    $days[(string) $cube['date']][(string) $rate['currency']] = [
                        'value' => (float) $rate,
                        'multiplier' => max(1, (int) ($rate['multiplier'] ?? 1)),
                    ];
                }
            }
        }
        $this->bnrYear = ['key' => $key, 'days' => $days];

        return $days;
    }

    /**
     * The average annual exchange rate the National Bank of Romania publishes for a year
     * (the simple mean of its twelve monthly averages, each the mean of that month's daily rates).
     *
     * Income from renting out property for a rent expressed in a foreign currency, paid by a
     * natural person, is converted to lei with this rate (Codul fiscal, venituri din cedarea
     * folosinței bunurilor): the gross annual income is the contractual rent evaluated at the
     * average annual rate of the year the income was earned. A rent paid by a company is taxed
     * at source and uses the rate of the day before the payment instead.
     *
     * The rates BNR published are listed here; for a year that is not listed the mean of the
     * monthly means is computed from the daily series and reported as `computed`, so the caller
     * can tell an official figure from an estimate.
     *
     * @return array{rate: float, source: string}|null
     */
    public function getAnnualAverageRate(string $currency, int $year): ?array
    {
        $currency = strtoupper(trim($currency));
        if ($currency === 'RON' || $currency === '') {
            return ['rate' => 1.0, 'source' => 'ron'];
        }
        if ($year < 2005 || $year > (int) date('Y')) {
            return null;
        }

        $complete = $year < (int) date('Y');
        $cacheKey = sprintf('bnr_annual_average_%s_%d', $currency, $year);
        $cached = $this->cache->get($cacheKey, function (ItemInterface $item) use ($currency, $year, $complete) {
            // A closed year never changes; the running one is refreshed daily.
            $item->expiresAfter($complete ? self::LAST_GOOD_TTL : self::FRESH_TTL);
            $monthly = $this->monthlyAveragesFromBnr($currency, $year);
            if ($monthly === []) {
                $item->expiresAfter(self::STALE_RETRY_TTL);

                return null;
            }

            return ['months' => count($monthly), 'rate' => round(array_sum($monthly) / count($monthly), 4)];
        });

        if (!is_array($cached)) {
            return null;
        }
        if ($complete && $cached['months'] < 12) {
            return null;
        }

        return ['rate' => $cached['rate'], 'source' => 'bnr', 'months' => $cached['months']];
    }

    /**
     * BNR's mean rate of each month of a year, keyed by month number (1–12; a running year
     * has only the months published so far). Cached like the annual average. Empty when BNR
     * is unreachable; RON maps to 1.0 for every month.
     *
     * @return array<int, float>
     */
    public function getMonthlyAverageRates(string $currency, int $year): array
    {
        $currency = strtoupper(trim($currency));
        if ($currency === 'RON' || $currency === '') {
            return array_fill_keys(range(1, 12), 1.0);
        }
        if ($year < 2005 || $year > (int) date('Y')) {
            return [];
        }
        $complete = $year < (int) date('Y');
        $cacheKey = sprintf('bnr_monthly_averages_%s_%d', $currency, $year);
        $months = $this->cache->get($cacheKey, function (ItemInterface $item) use ($currency, $year, $complete) {
            $item->expiresAfter($complete ? self::LAST_GOOD_TTL : self::FRESH_TTL);
            $monthly = $this->monthlyAveragesFromBnr($currency, $year);
            if ($monthly === []) {
                $item->expiresAfter(self::STALE_RETRY_TTL);
            }

            return $monthly;
        });
        $out = [];
        foreach (array_values((array) $months) as $i => $rate) {
            $out[$i + 1] = round((float) $rate, 4);
        }

        return $out;
    }

    /**
     * The mean rate of each month of a year, from BNR's own file for that year. BNR computes
     * the annual average as the simple mean of these monthly means, which is why the yearly
     * figure differs slightly from the mean of all daily rates.
     *
     * @return list<float>
     */
    private function monthlyAveragesFromBnr(string $currency, int $year): array
    {
        try {
            $response = $this->httpClient->request('GET', sprintf(self::BNR_YEAR_URL, $year), [
                'timeout' => 20,
                'verify_peer' => false,
                'verify_host' => false,
            ]);
            $xml = new \SimpleXMLElement($response->getContent());
        } catch (\Throwable $e) {
            $this->logger->error('[BNR] Failed to load the yearly exchange rates', ['year' => $year, 'error' => $e->getMessage()]);

            return [];
        }

        $perMonth = [];
        foreach ($xml->Body->Cube as $cube) {
            $date = (string) ($cube->attributes()['date'] ?? '');
            if ($date === '') {
                continue;
            }
            foreach ($cube->children() as $rate) {
                if ((string) ($rate->attributes()['currency'] ?? '') !== $currency) {
                    continue;
                }
                $multiplier = (int) ($rate->attributes()['multiplier'] ?? 1);
                $value = (float) $rate;
                if ($value > 0.0) {
                    $perMonth[substr($date, 0, 7)][] = $value / max(1, $multiplier);
                }
            }
        }
        ksort($perMonth);

        return array_values(array_map(static fn (array $days) => array_sum($days) / count($days), $perMonth));
    }

    /**
     * ECB reference rates (1 EUR = x units) per series and day, from the ECB data portal
     * (CSV), cached per window.
     *
     * @param list<string> $series ISO codes, e.g. ['RON', 'USD']
     * @return array<string, array<string, float>>|null [currency => [Y-m-d => value]]
     */
    private function fetchEcbWindow(array $series, \DateTimeImmutable $start, \DateTimeImmutable $end): ?array
    {
        $key = sprintf('ecb_rates_%s_%s_%s', implode('_', $series), $start->format('Ymd'), $end->format('Ymd'));
        $immutable = $end < new \DateTimeImmutable('today');

        return $this->cache->get($key, function (ItemInterface $item) use ($series, $start, $end, $immutable): ?array {
            $item->expiresAfter($immutable ? self::LAST_GOOD_TTL : 3600);
            if (($this->downUntil['ecb'] ?? 0) > time()) {
                $item->expiresAfter(self::DOWN_RETRY_SECONDS);
                return null;
            }
            try {
                $response = $this->httpClient->request('GET', sprintf(self::ECB_URL, implode('+', $series)), [
                    'timeout' => 10,
                    'query' => ['startPeriod' => $start->format('Y-m-d'), 'endPeriod' => $end->format('Y-m-d'), 'format' => 'csvdata'],
                ]);
                $csv = $response->getContent();
            } catch (\Throwable $e) {
                if ($e instanceof TransportExceptionInterface) {
                    $this->downUntil['ecb'] = time() + self::DOWN_RETRY_SECONDS;
                }
                $this->logger->error('[ECB] Failed to load reference rates', ['error' => $e->getMessage()]);
                $item->expiresAfter(self::STALE_RETRY_TTL);
                return null;
            }

            $lines = preg_split('/\r?\n/', trim($csv)) ?: [];
            $header = str_getcsv(array_shift($lines) ?? '');
            $iCur = array_search('CURRENCY', $header, true);
            $iDate = array_search('TIME_PERIOD', $header, true);
            $iVal = array_search('OBS_VALUE', $header, true);
            if ($iCur === false || $iDate === false || $iVal === false) {
                $item->expiresAfter(self::STALE_RETRY_TTL);
                return null;
            }
            $table = [];
            foreach ($lines as $line) {
                $cols = str_getcsv($line);
                $value = $cols[$iVal] ?? '';
                if (!isset($cols[$iCur], $cols[$iDate]) || !is_numeric($value) || (float) $value <= 0) {
                    continue;
                }
                $table[strtoupper($cols[$iCur])][$cols[$iDate]] = (float) $value;
            }

            return $table;
        });
    }

    /**
     * Convert an amount from one currency to RON.
     *
     * @return array{amount: string, rate: string, from: string, to: string}
     */
    public function convertToRon(float $amount, string $fromCurrency): array
    {
        $rate = $this->getRate($fromCurrency);

        if ($rate === null) {
            throw new \RuntimeException(sprintf('Currency %s not supported by BNR.', $fromCurrency));
        }

        $converted = $amount * $rate;

        return [
            'amount' => number_format($converted, 2, '.', ''),
            'rate' => number_format($rate, 4, '.', ''),
            'from' => strtoupper($fromCurrency),
            'to' => 'RON',
        ];
    }

    /**
     * Convert an amount between two currencies via RON.
     *
     * @return array{amount: string, rate: string, from: string, to: string}
     */
    public function convert(float $amount, string $from, string $to): array
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return [
                'amount' => number_format($amount, 2, '.', ''),
                'rate' => '1.0000',
                'from' => $from,
                'to' => $to,
            ];
        }

        $fromRate = $this->getRate($from);
        $toRate = $this->getRate($to);

        if ($fromRate === null) {
            throw new \RuntimeException(sprintf('Currency %s not supported.', $from));
        }
        if ($toRate === null) {
            throw new \RuntimeException(sprintf('Currency %s not supported.', $to));
        }

        // Convert: amount in FROM -> RON -> TO
        $amountInRon = $amount * $fromRate;
        $converted = $amountInRon / $toRate;
        $crossRate = $fromRate / $toRate;

        return [
            'amount' => number_format($converted, 2, '.', ''),
            'rate' => number_format($crossRate, 4, '.', ''),
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * Build a SQL CASE expression that resolves a BNR fallback rate for each distinct
     * currency in a company table. Used as the COALESCE fallback when exchange_rate is NULL.
     *
     * The list of currencies comes from the company stats cache; the rates are read fresh on
     * every call because they change daily.
     *
     * @param string $currencyColumn Column/alias referencing the currency (e.g. 'currency', 'i.currency')
     * @param string $table          Source table to scan for distinct currencies
     */
    public function buildFallbackRateSql(Connection $conn, string $companyId, string $defaultCurrency, string $currencyColumn = 'currency', string $table = 'invoice'): string
    {
        try {
            $currencies = $table === 'invoice'
                ? array_values(array_unique(array_merge([], ...array_values($this->getInvoiceCurrencies($conn, $companyId, $defaultCurrency)))))
                : $this->cachedStat($companyId, 'currencies|' . $table . '|' . $defaultCurrency, fn () => $conn->fetchFirstColumn(
                    "SELECT DISTINCT currency FROM $table WHERE company_id = :companyId AND deleted_at IS NULL AND currency != :defaultCurrency",
                    ['companyId' => $companyId, 'defaultCurrency' => $defaultCurrency]
                ));
        } catch (\Throwable) {
            return '1';
        }

        return $this->buildFallbackRateSqlForCurrencies($currencies, $currencyColumn);
    }

    /**
     * The CASE expression of buildFallbackRateSql() for a list of currencies the caller
     * already holds, so a caller that needs it for two column aliases reads the list once.
     *
     * @param string[] $currencies
     */
    public function buildFallbackRateSqlForCurrencies(array $currencies, string $currencyColumn = 'currency'): string
    {
        $fallbackRateSql = '1';
        try {
            $cases = [];
            foreach ($currencies as $cur) {
                $bnrRate = $this->getRate($cur);
                if ($bnrRate !== null) {
                    $cases[] = sprintf("WHEN %s = '%s' THEN %s", $currencyColumn, addslashes($cur), $bnrRate);
                }
            }
            if ($cases) {
                $fallbackRateSql = 'CASE ' . implode(' ', $cases) . ' ELSE 1 END';
            }
        } catch (\Throwable) {
            // BNR unavailable: fall back to 1 (no conversion)
        }

        return $fallbackRateSql;
    }

    /**
     * Currencies other than $defaultCurrency on the company's live invoices, grouped by
     * direction ('' for invoices without one). Cached per company until its next write.
     *
     * @return array<string, string[]>
     */
    public function getInvoiceCurrencies(Connection $conn, string $companyId, string $defaultCurrency): array
    {
        return $this->cachedStat($companyId, 'currencies|invoice|' . $defaultCurrency, static function () use ($conn, $companyId, $defaultCurrency): array {
            $rows = $conn->fetchAllAssociative(
                'SELECT DISTINCT direction, currency FROM invoice WHERE company_id = :companyId AND deleted_at IS NULL AND currency != :defaultCurrency',
                ['companyId' => $companyId, 'defaultCurrency' => $defaultCurrency]
            );
            $byDirection = [];
            foreach ($rows as $row) {
                $byDirection[(string) $row['direction']][] = (string) $row['currency'];
            }

            return $byDirection;
        });
    }

    /** Whether any live invoice of the given direction is in a currency other than $defaultCurrency. */
    public function hasForeignCurrencies(Connection $conn, string $companyId, string $defaultCurrency, string $direction): bool
    {
        return !empty($this->getInvoiceCurrencies($conn, $companyId, $defaultCurrency)[$direction]);
    }

    private function cachedStat(string $companyId, string $key, callable $compute): mixed
    {
        return $this->statsCache !== null ? $this->statsCache->get($companyId, $key, $compute, self::STATS_TTL) : $compute();
    }

    /**
     * @return array{date: string, rates: array<string, array{value: float, multiplier: int}>}|null
     */
    private function fetchFromBnr(): ?array
    {
        try {
            // BNR's TLS chain occasionally trips outdated CA bundles in Linux
            // containers ("certificate has expired" even when the browser is
            // happy). The endpoint is public read-only, no auth, no PII —
            // skipping verification has no security cost here.
            $response = $this->httpClient->request('GET', self::BNR_URL, [
                'timeout' => 10,
                'verify_peer' => false,
                'verify_host' => false,
            ]);
            $xml = new \SimpleXMLElement($response->getContent());
        } catch (\Throwable $e) {
            $this->logger->error('[BNR] Failed to load exchange rates', ['error' => $e->getMessage()]);
            return null;
        }

        $date = (string) $xml->Body->Cube->attributes()['date'];
        $rates = [];

        foreach ($xml->Body->Cube->children() as $rate) {
            $currency = (string) $rate->attributes()['currency'];
            $value = (float) $rate;
            $multiplier = (int) ($rate->attributes()['multiplier'] ?? 1);

            $rates[$currency] = [
                'value' => $value,
                'multiplier' => $multiplier,
            ];
        }

        $this->logger->info('[BNR] Exchange rates loaded', ['date' => $date, 'count' => count($rates)]);

        return [
            'date' => $date,
            'rates' => $rates,
        ];
    }

    private function storeLastGood(array $rates): void
    {
        $item = $this->cachePool->getItem(self::LAST_GOOD_KEY);
        $item->set($rates);
        $item->expiresAfter(self::LAST_GOOD_TTL);
        $this->cachePool->save($item);
    }

    /**
     * @return array{date: string, rates: array<string, array{value: float, multiplier: int}>}|null
     */
    private function loadLastGood(): ?array
    {
        $item = $this->cachePool->getItem(self::LAST_GOOD_KEY);
        return $item->isHit() ? $item->get() : null;
    }

    /**
     * Log a CRITICAL line once per day so monitoring (Sentry, log aggregation)
     * can alert without being spammed every time someone hits an invoice page.
     */
    private function logFailureOnce(string $message): void
    {
        $key = 'bnr_failure_critical_' . date('Y-m-d');
        $sentinel = $this->cachePool->getItem($key);
        if ($sentinel->isHit()) {
            return;
        }
        $sentinel->set(true);
        $sentinel->expiresAfter(self::FAILURE_NOTIFICATION_TTL);
        $this->cachePool->save($sentinel);
        $this->logger->critical('[BNR] ' . $message);
    }
}
