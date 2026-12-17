<?php

declare(strict_types=1);

namespace App\Service\Declaration;

use App\Service\ExchangeRateService;

/**
 * Hands every return being populated its own RonConversion.
 */
class InvoiceRonConverter
{
    private bool $missingAsOne = false;

    public function __construct(
        private readonly ExchangeRateService $exchangeRates,
    ) {
    }

    public function open(): RonConversion
    {
        return new RonConversion($this->exchangeRates, $this->missingAsOne);
    }

    /**
     * Runs $populate the way returns were generated before the dated rate: an invoice without a
     * stored rate counts 1 to 1. Only for comparing with returns already filed.
     *
     * @template T
     *
     * @param callable(): T $populate
     *
     * @return T
     */
    public function withMissingRateAsOne(callable $populate): mixed
    {
        $this->missingAsOne = true;
        try {
            return $populate();
        } finally {
            $this->missingAsOne = false;
        }
    }
}
