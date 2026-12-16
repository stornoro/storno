<?php

declare(strict_types=1);

namespace App\Service\Product;

/**
 * What the invoice says about a line besides its text: the billed period (UBL InvoicePeriod on
 * the line, else on the document) and the contract the document refers to.
 *
 * With a period, a date in the line text that equals its start or end is the period for certain,
 * and any other date in the text is part of the name. A number equal to the contract reference
 * is always part of the name.
 */
final class LineHints
{
    public function __construct(
        public readonly ?\DateTimeImmutable $periodStart = null,
        public readonly ?\DateTimeImmutable $periodEnd = null,
        public readonly ?string $contractReference = null,
    ) {
    }

    public static function fromLine(ProductLine $line): ?self
    {
        if ($line->periodStart === null && $line->periodEnd === null && $line->contractReference === null) {
            return null;
        }

        return new self($line->periodStart, $line->periodEnd, $line->contractReference);
    }

    /** From the dates stored on an invoice line (Y-m-d strings), as the backfill reads them. */
    public static function fromStrings(?string $start, ?string $end): ?self
    {
        $s = $start ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $start) ?: null) : null;
        $e = $end ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $end) ?: null) : null;

        return $s || $e ? new self($s, $e) : null;
    }

    public function hasPeriod(): bool
    {
        return $this->periodStart !== null || $this->periodEnd !== null;
    }
}
