<?php

declare(strict_types=1);

namespace App\Service\Declaration;

use App\Entity\Invoice;
use App\Service\ExchangeRateService;

/**
 * The lei amounts of one return. The rate of an invoice is the one stored on it, otherwise
 * ExchangeRateService::getInvoiceRate(): the original's for a storno, else the last BNR rate before
 * the tax date. Invoices without any rate are collected and assertComplete() refuses the return.
 *
 * Every line is converted on its own and rounded to 2 decimals, half away from zero, so a storno
 * cancels its original to the ban.
 */
final class RonConversion
{
    /** @var \WeakMap<Invoice, string> */
    private \WeakMap $rates;

    /** @var array<string, int> */
    private array $missing = [];

    private ?string $example = null;

    public function __construct(
        private readonly ExchangeRateService $exchangeRates,
        private readonly bool $missingAsOne = false,
    ) {
        $this->rates = new \WeakMap();
    }

    /** Lei per unit of the invoice currency, 4 decimals. "1.0000" for lei, and for a missing rate until assertComplete(). */
    public function rate(Invoice $invoice): string
    {
        return $this->rates[$invoice] ??= $this->resolve($invoice);
    }

    /** Lei per unit of a currency on a day, for an amount that is not in its invoice's currency. */
    public function rateOn(string $currency, \DateTimeInterface $day, ?string $document = null): string
    {
        $rate = $this->missingAsOne ? 1.0 : $this->exchangeRates->getRateValidOn($currency, $day);

        return $rate !== null ? number_format($rate, 4, '.', '') : $this->missing(strtoupper($currency), $document);
    }

    public function amount(?string $amount, Invoice $invoice): string
    {
        return self::convert($amount ?? '0.00', $this->rate($invoice));
    }

    /** $amount × $rate, 2 decimals, half away from zero. bcmul alone truncates. */
    public static function convert(string $amount, string $rate): string
    {
        if (bccomp($rate, '1', 6) === 0) {
            return $amount;
        }
        $exact = bcmul($amount, $rate, 8);

        return bcadd($exact, bccomp($exact, '0', 8) < 0 ? '-0.005' : '0.005', 2);
    }

    /** @throws MissingExchangeRateException when an invoice used so far has no rate */
    public function assertComplete(): void
    {
        if ($this->missing !== []) {
            ksort($this->missing);
            throw new MissingExchangeRateException($this->missing, $this->example);
        }
    }

    private function resolve(Invoice $invoice): string
    {
        $currency = strtoupper($invoice->getCurrency() ?: 'RON');
        if ($currency === 'RON') {
            return '1.0000';
        }
        $stored = (string) $invoice->getExchangeRate();
        if ((float) $stored > 0.0) {
            return bcadd($stored, '0', 4);
        }
        if ($this->missingAsOne) {
            return '1.0000';
        }

        return $this->exchangeRates->getInvoiceRate($invoice) ?? $this->missing($currency, $invoice->getNumber());
    }

    private function missing(string $currency, ?string $document): string
    {
        $this->missing[$currency] = ($this->missing[$currency] ?? 0) + 1;
        $this->example ??= $document;

        return '1.0000';
    }
}
