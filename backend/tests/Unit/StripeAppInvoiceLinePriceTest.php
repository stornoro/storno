<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\StripeAppInvoiceService;
use PHPUnit\Framework\TestCase;

/**
 * A Stripe line reaches the backend in two shapes: normalized by the app, with unit_amount, or
 * raw from a webhook event, where amount is the total of the line.
 */
class StripeAppInvoiceLinePriceTest extends TestCase
{
    public function testLinePostedByTheApp(): void
    {
        self::assertSame(29.0, StripeAppInvoiceService::unitPrice(['quantity' => 3, 'amount' => 8700, 'unit_amount' => 2900]));
    }

    public function testRawEventLineWithPrice(): void
    {
        self::assertSame(29.0, StripeAppInvoiceService::unitPrice(['quantity' => 3, 'amount' => 8700, 'price' => ['unit_amount' => 2900]]));
    }

    public function testRawEventLineWithPricing(): void
    {
        self::assertSame(29.0, StripeAppInvoiceService::unitPrice(['quantity' => 3, 'amount' => 8700, 'pricing' => ['unit_amount_decimal' => '2900']]));
    }

    public function testRawEventLineWithoutAnyUnitPrice(): void
    {
        self::assertSame(29.0, StripeAppInvoiceService::unitPrice(['quantity' => 3, 'amount' => 8700, 'price' => ['unit_amount' => null]]));
    }

    public function testLineTotalThatDoesNotDivideEvenly(): void
    {
        self::assertSame(33.3333, StripeAppInvoiceService::unitPrice(['quantity' => 3, 'amount' => 10000]));
    }

    public function testSingleUnitLine(): void
    {
        self::assertSame(249.0, StripeAppInvoiceService::unitPrice(['quantity' => 1, 'amount' => 24900]));
    }
}
