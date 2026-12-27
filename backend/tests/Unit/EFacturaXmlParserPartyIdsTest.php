<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\DTO\Sync\ParsedParty;
use App\Service\Anaf\EFacturaXmlParser;
use PHPUnit\Framework\TestCase;

/**
 * Which identifier of a party is its fiscal code and which is its trade register number. A party
 * not registered for VAT has no PartyTaxScheme, and issuers place the two values differently.
 */
class EFacturaXmlParserPartyIdsTest extends TestCase
{
    private function buyer(string $partyXml): ParsedParty
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
         xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
         xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
    <cbc:ID>PID-0007</cbc:ID>
    <cbc:IssueDate>2026-05-11</cbc:IssueDate>
    <cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>
    <cbc:DocumentCurrencyCode>RON</cbc:DocumentCurrencyCode>
    <cac:AccountingCustomerParty><cac:Party>
        <cac:PartyName><cbc:Name>Atelier Exemplu SRL</cbc:Name></cac:PartyName>
        {$partyXml}
    </cac:Party></cac:AccountingCustomerParty>
    <cac:LegalMonetaryTotal>
        <cbc:TaxInclusiveAmount currencyID="RON">100.00</cbc:TaxInclusiveAmount>
    </cac:LegalMonetaryTotal>
</Invoice>
XML;

        $buyer = (new EFacturaXmlParser())->parse($xml)->buyer;
        self::assertNotNull($buyer);

        return $buyer;
    }

    public function testNonVatPayerWithRegisterNumberInPartyIdentification(): void
    {
        $buyer = $this->buyer(
            '<cac:PartyIdentification><cbc:ID>J12/3456/2019</cbc:ID></cac:PartyIdentification>
             <cac:PartyLegalEntity><cbc:RegistrationName>Atelier Exemplu SRL</cbc:RegistrationName><cbc:CompanyID>41234567</cbc:CompanyID></cac:PartyLegalEntity>',
        );

        self::assertSame('41234567', $buyer->cif);
        self::assertSame('J12/3456/2019', $buyer->registrationNumber);
        self::assertNull($buyer->vatCode);
    }

    public function testNonVatPayerWithFiscalCodeInPartyIdentification(): void
    {
        $buyer = $this->buyer(
            '<cac:PartyIdentification><cbc:ID>41234567</cbc:ID></cac:PartyIdentification>
             <cac:PartyLegalEntity><cbc:CompanyID>J2024012345678</cbc:CompanyID></cac:PartyLegalEntity>',
        );

        self::assertSame('41234567', $buyer->cif);
        self::assertSame('J2024012345678', $buyer->registrationNumber);
    }

    public function testNonVatPayerWithOnlyTheLegalIdentifier(): void
    {
        $buyer = $this->buyer('<cac:PartyLegalEntity><cbc:CompanyID>41234567</cbc:CompanyID></cac:PartyLegalEntity>');

        self::assertSame('41234567', $buyer->cif);
        self::assertNull($buyer->registrationNumber);
    }

    public function testVatPayerKeepsTheTaxSchemeCode(): void
    {
        $buyer = $this->buyer(
            '<cac:PartyTaxScheme><cbc:CompanyID>RO41234567</cbc:CompanyID><cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>
             <cac:PartyLegalEntity><cbc:CompanyID>J12/3456/2019</cbc:CompanyID></cac:PartyLegalEntity>',
        );

        self::assertSame('41234567', $buyer->cif);
        self::assertSame('RO41234567', $buyer->vatCode);
        self::assertSame('J12/3456/2019', $buyer->registrationNumber);
    }

    public function testVatPayerDoesNotGetItsFiscalCodeAsRegisterNumber(): void
    {
        $buyer = $this->buyer(
            '<cac:PartyTaxScheme><cbc:CompanyID>RO41234567</cbc:CompanyID><cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>
             <cac:PartyLegalEntity><cbc:CompanyID>41234567</cbc:CompanyID></cac:PartyLegalEntity>',
        );

        self::assertSame('41234567', $buyer->cif);
        self::assertNull($buyer->registrationNumber);
    }

    public function testForeignPartyKeepsItsIdentifiers(): void
    {
        $buyer = $this->buyer(
            '<cac:PartyIdentification><cbc:ID>HRB 123456</cbc:ID></cac:PartyIdentification>
             <cac:PartyLegalEntity><cbc:CompanyID>DE-ABC-77</cbc:CompanyID></cac:PartyLegalEntity>',
        );

        self::assertSame('HRB 123456', $buyer->cif);
        self::assertSame('DE-ABC-77', $buyer->registrationNumber);
    }
}
