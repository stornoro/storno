<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\StripeAppInvoiceService;
use PHPUnit\Framework\TestCase;

/**
 * The Storno invoice has the total of the Stripe invoice, whatever shape the lines arrive in:
 * normalized by the app, or raw from a webhook event, with discounts and taxes.
 */
class StripeAppInvoiceGrossLinesTest extends TestCase
{
    /** @param list<array{quantity: string, unitPrice: string}> $lines */
    private static function sum(array $lines): string
    {
        $sum = '0.00';
        foreach ($lines as $line) {
            $sum = bcadd($sum, bcmul($line['quantity'], $line['unitPrice'], 2), 2);
        }

        return $sum;
    }

    public function testPlainLinesKeepQuantityAndUnitPrice(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 33600,
            'lines' => ['data' => [
                ['description' => 'Plan', 'quantity' => 1, 'amount' => 24900],
                ['description' => 'Seats', 'quantity' => 3, 'amount' => 8700],
            ]],
        ]);

        self::assertSame(['description' => 'Plan', 'quantity' => '1', 'unitPrice' => '249.00'], $lines[0]);
        self::assertSame(['description' => 'Seats', 'quantity' => '3', 'unitPrice' => '29.00'], $lines[1]);
        self::assertSame('336.00', self::sum($lines));
    }

    public function testLineTotalIsNeverTakenAsUnitPrice(): void
    {
        // What the app posts: unit_amount next to the line total.
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 8700,
            'lines' => ['data' => [['quantity' => 3, 'amount' => 8700, 'unit_amount' => 2900]]],
        ]);

        self::assertSame('29.00', $lines[0]['unitPrice']);
        self::assertSame('87.00', self::sum($lines));
    }

    public function testDiscountOnTheLine(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 8000,
            'lines' => ['data' => [
                ['quantity' => 2, 'amount' => 10000, 'discount_amounts' => [['amount' => 2000, 'discount' => 'di_x']]],
            ]],
        ]);

        self::assertSame([['description' => null, 'quantity' => '2', 'unitPrice' => '40.00']], $lines);
    }

    public function testTaxOnTopIsAddedAndTaxInsideIsNot(): void
    {
        $onTop = StripeAppInvoiceService::grossLines([
            'total' => 12100,
            'lines' => ['data' => [['quantity' => 1, 'amount' => 10000, 'tax_amounts' => [['amount' => 2100, 'inclusive' => false]]]]],
        ]);
        $inside = StripeAppInvoiceService::grossLines([
            'total' => 12100,
            'lines' => ['data' => [['quantity' => 1, 'amount' => 12100, 'tax_amounts' => [['amount' => 2100, 'inclusive' => true]]]]],
        ]);

        self::assertSame('121.00', $onTop[0]['unitPrice']);
        self::assertSame('121.00', $inside[0]['unitPrice']);
    }

    public function testTaxesInTheNewerLineShape(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 12100,
            'lines' => ['data' => [['quantity' => 1, 'amount' => 10000, 'taxes' => [['amount' => 2100, 'tax_behavior' => 'exclusive']]]]],
        ]);

        self::assertSame('121.00', $lines[0]['unitPrice']);
    }

    public function testLinesWithoutDiscountDataAreScaledToTheInvoiceTotal(): void
    {
        // The app posts amount only. A 10% coupon shows in the invoice total alone.
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 30240,
            'lines' => ['data' => [
                ['quantity' => 1, 'amount' => 24900],
                ['quantity' => 3, 'amount' => 8700],
            ]],
        ]);

        self::assertSame('302.40', self::sum($lines));
        self::assertSame('224.10', $lines[0]['unitPrice']);
        self::assertSame(['description' => null, 'quantity' => '3', 'unitPrice' => '26.10'], $lines[1]);
    }

    public function testLastLineTakesTheRounding(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 10000,
            'lines' => ['data' => [
                ['quantity' => 1, 'amount' => 3333],
                ['quantity' => 1, 'amount' => 3333],
                ['quantity' => 1, 'amount' => 3333],
            ]],
        ]);

        self::assertSame('100.00', self::sum($lines));
    }

    public function testAmountThatDoesNotDivideBecomesOneUnit(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 10000,
            'lines' => ['data' => [['description' => '3 x Pack', 'quantity' => 3, 'amount' => 10000]]],
        ]);

        self::assertSame([['description' => '3 x Pack', 'quantity' => '1', 'unitPrice' => '100.00']], $lines);
    }

    public function testFullDiscountGivesZeroLines(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 0,
            'lines' => ['data' => [['quantity' => 1, 'amount' => 4900]]],
        ]);

        self::assertSame('0.00', self::sum($lines));
    }

    public function testInvoiceWithoutLinesBecomesOneLineOfItsTotal(): void
    {
        self::assertSame(
            [['description' => null, 'quantity' => '1', 'unitPrice' => '72.00']],
            StripeAppInvoiceService::grossLines(['total' => 7200, 'amount_due' => 0]),
        );
        self::assertSame('72.00', StripeAppInvoiceService::grossLines(['amount_due' => 7200])[0]['unitPrice']);
        self::assertSame([], StripeAppInvoiceService::grossLines([]));
    }

    public function testLineWithUnitPriceAndNoAmount(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'amount_due' => 11900,
            'lines' => ['data' => [['description' => 'Service', 'unit_amount' => 2500, 'quantity' => 4]]],
        ]);

        self::assertSame([['description' => 'Service', 'quantity' => '4', 'unitPrice' => '25.00']], $lines);
    }

    public function testProrationCreditLine(): void
    {
        $lines = StripeAppInvoiceService::grossLines([
            'total' => 5000,
            'lines' => ['data' => [
                ['quantity' => 1, 'amount' => -2000],
                ['quantity' => 1, 'amount' => 7000],
            ]],
        ]);

        self::assertSame('-20.00', $lines[0]['unitPrice']);
        self::assertSame('50.00', self::sum($lines));
    }
}
