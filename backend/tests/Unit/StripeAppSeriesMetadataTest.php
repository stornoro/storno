<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\StripeAppInvoiceService;
use PHPUnit\Framework\TestCase;

/**
 * Where the metadata value that picks the invoice series is read from on a Stripe invoice.
 */
class StripeAppSeriesMetadataTest extends TestCase
{
    public function testLineMetadataComesFirst(): void
    {
        $value = StripeAppInvoiceService::metadataValue([
            'metadata' => ['app' => 'gamma'],
            'subscription_details' => ['metadata' => ['app' => 'beta']],
            'lines' => ['data' => [
                ['metadata' => []],
                ['metadata' => ['app' => ' alpha ']],
            ]],
        ], 'app');

        self::assertSame('alpha', $value);
    }

    public function testSubscriptionDetailsInBothShapes(): void
    {
        self::assertSame('beta', StripeAppInvoiceService::metadataValue([
            'subscription_details' => ['metadata' => ['app' => 'beta']],
        ], 'app'));
        self::assertSame('beta', StripeAppInvoiceService::metadataValue([
            'parent' => ['subscription_details' => ['metadata' => ['app' => 'beta']]],
        ], 'app'));
    }

    public function testInvoiceMetadataIsTheLastResort(): void
    {
        self::assertSame('gamma', StripeAppInvoiceService::metadataValue([
            'metadata' => ['app' => 'gamma'],
            'lines' => ['data' => [['metadata' => ['other' => 'x']]]],
        ], 'app'));
    }

    public function testNoValue(): void
    {
        self::assertNull(StripeAppInvoiceService::metadataValue(['metadata' => ['app' => '  ']], 'app'));
        self::assertNull(StripeAppInvoiceService::metadataValue(['lines' => ['data' => [['metadata' => null]]]], 'app'));
        self::assertNull(StripeAppInvoiceService::metadataValue([], 'app'));
    }
}
