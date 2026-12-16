<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\DTO\Sync\ParsedInvoice;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Enum\InvoiceDirection;
use App\Service\Anaf\EFacturaXmlParser;
use App\Service\Anaf\PrepaidSettlement;
use PHPUnit\Framework\TestCase;

/**
 * The total of a parsed document is what it is worth (TaxInclusiveAmount), never what is left to
 * pay (PayableAmount), and a declared advance becomes a payment.
 */
class EFacturaXmlParserTotalsTest extends TestCase
{
    private function xml(string $monetaryTotal, string $paymentMeans = ''): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
         xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
         xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
    <cbc:ID>TOT-0042</cbc:ID>
    <cbc:IssueDate>2026-05-11</cbc:IssueDate>
    <cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>
    <cbc:DocumentCurrencyCode>RON</cbc:DocumentCurrencyCode>
    {$paymentMeans}
    <cac:TaxTotal><cbc:TaxAmount currencyID="RON">210.00</cbc:TaxAmount></cac:TaxTotal>
    <cac:LegalMonetaryTotal>
        <cbc:TaxExclusiveAmount currencyID="RON">1000.00</cbc:TaxExclusiveAmount>
        {$monetaryTotal}
    </cac:LegalMonetaryTotal>
</Invoice>
XML;
    }

    private function parse(string $monetaryTotal, string $paymentMeans = ''): ParsedInvoice
    {
        return (new EFacturaXmlParser())->parse($this->xml($monetaryTotal, $paymentMeans));
    }

    public function testFullAdvanceKeepsTheDocumentTotal(): void
    {
        $parsed = $this->parse(
            '<cbc:TaxInclusiveAmount currencyID="RON">1210.00</cbc:TaxInclusiveAmount>
             <cbc:PrepaidAmount currencyID="RON">1210.00</cbc:PrepaidAmount>
             <cbc:PayableAmount currencyID="RON">0.00</cbc:PayableAmount>',
            '<cac:PaymentMeans><cbc:PaymentMeansCode>48</cbc:PaymentMeansCode></cac:PaymentMeans>',
        );

        self::assertSame('1210.00', $parsed->total);
        self::assertSame('0.00', $parsed->payableAmount);
        self::assertSame('1210.00', $parsed->prepaidAmount);
        self::assertSame('48', $parsed->paymentMeansCode);
        self::assertSame('1210.00', PrepaidSettlement::amount($parsed->total, $parsed->prepaidAmount));
    }

    public function testPartialAdvance(): void
    {
        $parsed = $this->parse(
            '<cbc:TaxInclusiveAmount currencyID="RON">1210.00</cbc:TaxInclusiveAmount>
             <cbc:PrepaidAmount currencyID="RON">400.00</cbc:PrepaidAmount>
             <cbc:PayableAmount currencyID="RON">810.00</cbc:PayableAmount>',
        );

        self::assertSame('1210.00', $parsed->total);
        self::assertSame('400.00', PrepaidSettlement::amount($parsed->total, $parsed->prepaidAmount));
    }

    public function testCarriedBalanceDoesNotInflateTheTotal(): void
    {
        // The issuer adds last month's unpaid balance to what is due now.
        $parsed = $this->parse(
            '<cbc:TaxInclusiveAmount currencyID="RON">1210.00</cbc:TaxInclusiveAmount>
             <cbc:PrepaidAmount currencyID="RON">-300.00</cbc:PrepaidAmount>
             <cbc:PayableAmount currencyID="RON">1510.00</cbc:PayableAmount>',
        );

        self::assertSame('1210.00', $parsed->total);
        self::assertSame('1510.00', $parsed->payableAmount);
        self::assertSame('0.00', PrepaidSettlement::amount($parsed->total, $parsed->prepaidAmount));
    }

    public function testNoAdvanceIsUnchanged(): void
    {
        $parsed = $this->parse(
            '<cbc:TaxInclusiveAmount currencyID="RON">1210.00</cbc:TaxInclusiveAmount>
             <cbc:PayableAmount currencyID="RON">1210.00</cbc:PayableAmount>',
        );

        self::assertSame('1210.00', $parsed->total);
        self::assertNull($parsed->prepaidAmount);
        self::assertNull($parsed->paymentMeansCode);
    }

    public function testRoundingStaysInTheTotal(): void
    {
        $parsed = $this->parse(
            '<cbc:TaxInclusiveAmount currencyID="RON">1210.03</cbc:TaxInclusiveAmount>
             <cbc:PayableRoundingAmount currencyID="RON">-0.03</cbc:PayableRoundingAmount>
             <cbc:PayableAmount currencyID="RON">1210.00</cbc:PayableAmount>',
        );

        self::assertSame('1210.00', $parsed->total);
    }

    public function testPayableAmountIsTheFallback(): void
    {
        $parsed = $this->parse('<cbc:PayableAmount currencyID="RON">1210.00</cbc:PayableAmount>');

        self::assertSame('1210.00', $parsed->total);
    }

    public function testAdvanceNeverExceedsTheTotalAndSkipsCreditNotes(): void
    {
        self::assertSame('1210.00', PrepaidSettlement::amount('1210.00', '1500.00'));
        self::assertSame('0.00', PrepaidSettlement::amount('-1210.00', '100.00'));
        self::assertSame('0.00', PrepaidSettlement::amount('0.00', '100.00'));
        self::assertSame('0.00', PrepaidSettlement::amount('1210.00', null));
    }

    public function testFullAdvanceSettlesTheInvoiceWithAPaymentRow(): void
    {
        $invoice = $this->invoice('1210.00');
        $payment = PrepaidSettlement::apply($invoice, new ParsedInvoice(total: '1210.00', prepaidAmount: '1210.00', paymentMeansCode: '48'));

        self::assertNotNull($payment);
        self::assertSame('1210.00', $payment->getAmount());
        self::assertSame('card', $payment->getPaymentMethod());
        self::assertSame('2026-05-11', $payment->getPaymentDate()->format('Y-m-d'));
        self::assertCount(1, $invoice->getPayments());
        self::assertSame('1210.00', $invoice->getAmountPaid());
        self::assertSame('0.00', $invoice->getBalance());
        self::assertSame('2026-05-11', $invoice->getPaidAt()?->format('Y-m-d'));
        self::assertSame('card', $invoice->getPaymentMethod());
    }

    public function testPartialAdvanceLeavesTheInvoiceOpen(): void
    {
        $invoice = $this->invoice('1210.00');
        PrepaidSettlement::apply($invoice, new ParsedInvoice(total: '1210.00', prepaidAmount: '400.00', paymentMeansCode: '10'));

        self::assertSame('400.00', $invoice->getAmountPaid());
        self::assertSame('810.00', $invoice->getBalance());
        self::assertNull($invoice->getPaidAt());
        // cash stays out of the cash register
        self::assertSame('other', $invoice->getPayments()->first()->getPaymentMethod());
    }

    public function testNoAdvanceAddsNothing(): void
    {
        $invoice = $this->invoice('1210.00');

        self::assertNull(PrepaidSettlement::apply($invoice, new ParsedInvoice(total: '1210.00')));
        self::assertCount(0, $invoice->getPayments());
        self::assertSame('0.00', $invoice->getAmountPaid());
    }

    private function invoice(string $total): Invoice
    {
        return (new Invoice())
            ->setCompany((new Company())->setName('Cumparator Test SRL'))
            ->setDirection(InvoiceDirection::INCOMING)
            ->setIssueDate(new \DateTimeImmutable('2026-05-11'))
            ->setCurrency('RON')
            ->setTotal($total);
    }
}
