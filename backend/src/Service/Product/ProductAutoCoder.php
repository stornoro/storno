<?php

declare(strict_types=1);

namespace App\Service\Product;

use App\Entity\Product;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Gives a code to a product that groups two or more line texts and is only ever bought: no code
 * yet, never coded automatically before, and no line on an outgoing document (an outgoing line
 * would copy the code onto new invoices and their PDFs).
 *
 * Codes are `A` and a number of at least four digits, sequential per company (A0001, A0002,
 * ..., A10000). The next number follows the highest code of that shape in the company (deleted
 * products included) and the highest number taken before. A number is taken by inserting it in
 * product_code_claim, whose primary key rejects a second insert, so two requests or processes
 * never get the same one; a rejected insert moves to the next number. Taken numbers are never
 * released, so a number is never reused. A number some product already carries as its code is
 * skipped.
 *
 * Product codes are not unique in the schema (idx_product_company_code is a plain index) and the
 * product form does not check them; the coder only makes sure it never adds a duplicate itself.
 */
class ProductAutoCoder
{
    public const PREFIX = 'A';
    private const ATTEMPTS = 50;

    /** Every table with a product_id that belongs to an outgoing document. */
    private const OUTGOING_SQL = "SELECT 1 FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE il.product_id = :p AND (i.direction IS NULL OR i.direction <> 'incoming')
        UNION ALL SELECT 1 FROM proforma_invoice_line WHERE product_id = :p
        UNION ALL SELECT 1 FROM recurring_invoice_line WHERE product_id = :p
        UNION ALL SELECT 1 FROM delivery_note_line WHERE product_id = :p
        UNION ALL SELECT 1 FROM receipt_line WHERE product_id = :p";

    public function __construct(private readonly Connection $conn)
    {
    }

    /** No code, and never given one by the coder (a code the user cleared stays cleared). */
    public function eligible(Product $product): bool
    {
        return trim((string) $product->getCode()) === '' && $product->getAutoCodedAt() === null;
    }

    /** Whether any line on an outgoing document points at the product. One query. */
    public function hasOutgoingLines(string $productId): bool
    {
        return $this->conn->fetchOne('SELECT EXISTS(' . self::OUTGOING_SQL . ')', ['p' => $productId]) == 1;
    }

    /**
     * Gives the product the next code when it is eligible. The caller has checked that it groups
     * at least two texts and has no outgoing line. Never flushes; returns the code or null.
     */
    public function assign(Product $product): ?string
    {
        if (!$this->eligible($product)) {
            return null;
        }
        $code = $this->claimNext($product->getCompany()->getId()->toRfc4122());
        $product->setCode($code);
        $product->setAutoCodedAt(new \DateTimeImmutable());

        return $code;
    }

    /** Takes the next free number of the company and returns its code. */
    public function claimNext(string $companyId): string
    {
        $next = $this->highestNumber($companyId) + 1;
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt, ++$next) {
            $code = self::format($next);
            try {
                $this->conn->executeStatement(
                    'INSERT INTO product_code_claim (company_id, code, claimed_at) VALUES (:c, :code, NOW())',
                    ['c' => $companyId, 'code' => $code],
                );
            } catch (UniqueConstraintViolationException) {
                continue;
            }
            // Taken now, but a product may already carry it as a code typed by hand: skip it.
            if ($this->conn->fetchOne('SELECT 1 FROM product WHERE company_id = :c AND code = :code LIMIT 1', ['c' => $companyId, 'code' => $code]) === false) {
                return $code;
            }
        }

        throw new \RuntimeException('No free product code found after ' . self::ATTEMPTS . ' attempts.');
    }

    /** The number the next code would get, without taking it (for a dry run). */
    public function peekNext(string $companyId): int
    {
        return $this->highestNumber($companyId) + 1;
    }

    public static function format(int $number): string
    {
        return self::PREFIX . str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    private function highestNumber(string $companyId): int
    {
        // Upper-case A only (ASCII compares the byte, the column collation would not), then four or more digits.
        $pattern = '^[0-9]{4,}$';

        return (int) $this->conn->fetchOne(
            'SELECT GREATEST(
                COALESCE((SELECT MAX(CAST(SUBSTRING(code, 2) AS UNSIGNED)) FROM product WHERE company_id = :c AND ASCII(code) = ASCII(:prefix) AND SUBSTRING(code, 2) REGEXP :re), 0),
                COALESCE((SELECT MAX(CAST(SUBSTRING(code, 2) AS UNSIGNED)) FROM product_code_claim WHERE company_id = :c), 0))',
            ['c' => $companyId, 're' => $pattern, 'prefix' => self::PREFIX],
        );
    }
}
