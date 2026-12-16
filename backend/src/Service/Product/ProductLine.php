<?php

declare(strict_types=1);

namespace App\Service\Product;

/**
 * One invoice line as the product matcher receives it: its text and unit, plus what the invoice
 * says around it (the billed period and the contract the document refers to).
 */
final class ProductLine
{
    public function __construct(
        public readonly string $description,
        public readonly string $unitOfMeasure,
        public readonly ?\DateTimeImmutable $periodStart = null,
        public readonly ?\DateTimeImmutable $periodEnd = null,
        public readonly ?string $contractReference = null,
        /** Our product code as the line carries it, when the caller found no product with it. */
        public readonly ?string $code = null,
        /** The line is on a received invoice. */
        public readonly bool $incoming = false,
    ) {
    }

    /**
     * @param array<string, mixed>|null $lineExtensions     the line's ublExtensions
     * @param array<string, mixed>|null $documentExtensions the invoice's ublExtensions
     */
    public static function fromUbl(string $description, string $unitOfMeasure, ?array $lineExtensions, ?array $documentExtensions = null, ?string $contractReference = null, ?string $code = null, bool $incoming = false): self
    {
        $period = $lineExtensions['invoicePeriod'] ?? $documentExtensions['invoicePeriod'] ?? null;
        $contract = $contractReference !== null && trim($contractReference) !== '' ? trim($contractReference) : null;

        $code = $code !== null && trim($code) !== '' ? trim($code) : null;

        return new self($description, $unitOfMeasure, self::date($period['startDate'] ?? null), self::date($period['endDate'] ?? null), $contract, $code, $incoming);
    }

    /** The text as stored on a product or an alias: trimmed, at most 255 characters. */
    public function name(): string
    {
        return mb_substr(trim($this->description), 0, 255);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: null;
    }
}
