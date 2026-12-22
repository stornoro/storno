<?php

namespace App\Tests\Unit;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Service\Export\SagaXmlExportService;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the SAGA invoice XML generator.
 *
 * generateInvoicesXml() was migrated from DOMDocument to XMLWriter for the
 * accounting export. These tests pin the output format that SAGA expects:
 * 2-space indent, &/</> escaped but quotes left raw, empty elements rendered
 * as <Name></Name> (never self-closing), and the Antet/Detalii structure.
 *
 * The service is built without its constructor — generateInvoicesXml does not
 * touch the injected ExchangeRateService.
 */
class SagaXmlExportServiceTest extends TestCase
{
    private SagaXmlExportService $service;

    protected function setUp(): void
    {
        $this->service = (new \ReflectionClass(SagaXmlExportService::class))
            ->newInstanceWithoutConstructor();
    }

    private function makeCompany(): Company
    {
        $c = new Company();
        $c->setName('Acme & Co <SRL>');
        $c->setCif(12345678);
        $c->setCountry('RO');
        $c->setCity('Cluj');
        $c->setState('CJ');

        return $c;
    }

    private function makeInvoice(string $number, string $typeCode, string $discount): Invoice
    {
        $inv = new Invoice();
        $inv->setCompany($this->makeCompany());
        $inv->setNumber($number);
        $inv->setIssueDate(new \DateTime('2026-05-15'));
        $inv->setDueDate(new \DateTime('2026-06-15'));
        $inv->setCurrency('RON');
        $inv->setReceiverName('Client & "Co" <2>');
        $inv->setReceiverCif('RO99887766');
        $inv->setDiscount($discount);
        $inv->setInvoiceTypeCode($typeCode);

        $line = new InvoiceLine();
        $line->setDescription('Produs <1> & "test"');
        $line->setUnitOfMeasure('buc');
        $line->setQuantity('2.000');
        $line->setUnitPrice('100.50');
        $line->setLineTotal('201.00');
        $line->setVatRate('19');
        $line->setVatAmount('38.19');
        $inv->addLine($line);

        return $inv;
    }

    public function testOutputIsWellFormedXml(): void
    {
        $xml = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000001', '380', '0')], $this->makeCompany());

        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml), 'Generated SAGA invoice XML must be well-formed');
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
    }

    public function testStructureAndIndentation(): void
    {
        $xml = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000001', '380', '0')], $this->makeCompany());

        $this->assertStringContainsString("<Facturi>\n  <Factura>\n    <Antet>\n", $xml);
        $this->assertStringContainsString('<Detalii>', $xml);
        $this->assertStringContainsString('<Continut>', $xml);
        $this->assertStringContainsString('<FacturaNumar>UEP2026000001</FacturaNumar>', $xml);
        $this->assertStringContainsString('<FacturaID>2026000001</FacturaID>', $xml);
    }

    public function testEscapingMatchesDomTextNode(): void
    {
        $xml = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000001', '380', '0')], $this->makeCompany());

        // & < > escaped; quotes left raw (as a DOM text node would render them).
        $this->assertStringContainsString('<FurnizorNume>Acme &amp; Co &lt;SRL&gt;</FurnizorNume>', $xml);
        $this->assertStringContainsString('<ClientNume>Client &amp; "Co" &lt;2&gt;</ClientNume>', $xml);
        $this->assertStringContainsString('<Descriere>Produs &lt;1&gt; &amp; "test"</Descriere>', $xml);
        $this->assertStringNotContainsString('&quot;', $xml);
    }

    public function testEmptyElementsAreNotSelfClosing(): void
    {
        $xml = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000001', '380', '0')], $this->makeCompany());

        $this->assertStringContainsString('<FurnizorCapital></FurnizorCapital>', $xml);
        $this->assertStringNotContainsString('<FurnizorCapital/>', $xml);
    }

    public function testReverseChargeTypeAndDiscount(): void
    {
        $xml = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000002', '389', '15.50')], $this->makeCompany(), true);

        $this->assertStringContainsString('<FacturaTaxareInversa>Da</FacturaTaxareInversa>', $xml);
        $this->assertStringContainsString('<FacturaTip>T</FacturaTip>', $xml);
        $this->assertStringContainsString('<FacturaDiscount>15.50</FacturaDiscount>', $xml);
    }

    /** An invoice of an OSS-registered company to a buyer of the given country. */
    private function makeOssInvoice(string $country, string $vatTotal, ?bool $viesValid = null): Invoice
    {
        $invoice = $this->makeInvoice('UEP2026000003', '380', '0');
        $invoice->getCompany()?->setOss(true);
        $invoice->setVatTotal($vatTotal);

        $client = new Client();
        $client->setName('Kunde GmbH');
        $client->setCountry($country);
        $client->setViesValid($viesValid);
        $invoice->setClient($client);
        $invoice->setBuyerSnapshot(['name' => 'Kunde GmbH', 'country' => $country]);

        return $invoice;
    }

    public function testOssInvoiceCarriesTheSpecialRegimeType(): void
    {
        $xml = $this->service->generateInvoicesXml([$this->makeOssInvoice('DE', '38.19')], $this->makeCompany());

        $this->assertStringContainsString('<FacturaTip>X</FacturaTip>', $xml);
    }

    public function testAStornoOfAnOssInvoiceKeepsTheSpecialRegimeType(): void
    {
        $storno = $this->makeOssInvoice('DE', '-38.19');
        $storno->setInvoiceTypeCode('381');
        $xml = $this->service->generateInvoicesXml([$storno], $this->makeCompany());

        $this->assertStringContainsString('<FacturaTip>X</FacturaTip>', $xml);
    }

    public function testAGreekBuyerIsOssUnderEitherCountryCode(): void
    {
        // GR is the ISO code a client stores, EL the prefix of a Greek VAT number
        foreach (['GR', 'EL'] as $country) {
            $xml = $this->service->generateInvoicesXml([$this->makeOssInvoice($country, '9.12')], $this->makeCompany());
            $this->assertStringContainsString('<FacturaTip>X</FacturaTip>', $xml, $country);
        }
    }

    public function testAnInvoiceWithoutVatIsNotOss(): void
    {
        // no VAT: an exemption or a non-taxable operation, whatever the buyer's country
        $xml = $this->service->generateInvoicesXml([$this->makeOssInvoice('DE', '0.00')], $this->makeCompany());
        $this->assertStringContainsString('<FacturaTip> </FacturaTip>', $xml);
        $this->assertStringNotContainsString('<FacturaTip>X</FacturaTip>', $xml);

        // outside the EU there is no OSS at all
        $xmlNonEu = $this->service->generateInvoicesXml([$this->makeOssInvoice('CH', '38.19')], $this->makeCompany());
        $this->assertStringContainsString('<FacturaTip> </FacturaTip>', $xmlNonEu);

        // a buyer with a valid VAT number is an intra-community supply, not OSS
        $xmlVies = $this->service->generateInvoicesXml([$this->makeOssInvoice('DE', '38.19', true)], $this->makeCompany());
        $this->assertStringContainsString('<FacturaTip> </FacturaTip>', $xmlVies);
    }

    public function testDiscountOmittedWhenZeroOrFlagOff(): void
    {
        $xmlFlagOff = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000002', '389', '15.50')], $this->makeCompany(), false);
        $this->assertStringNotContainsString('<FacturaDiscount>', $xmlFlagOff);

        $xmlZero = $this->service->generateInvoicesXml([$this->makeInvoice('UEP2026000001', '380', '0')], $this->makeCompany(), true);
        $this->assertStringNotContainsString('<FacturaDiscount>', $xmlZero);
    }

    private function makeClient(?string $code, ?string $vat, ?string $cui): Client
    {
        $c = new Client();
        $c->setName('Test Client');
        $c->setCountry('RO');
        $c->setClientCode($code);
        $c->setVatCode($vat);
        $c->setCui($cui);

        return $c;
    }

    public function testClientCodPrefersImportedClientCode(): void
    {
        $xml = $this->service->generateClientsXml([$this->makeClient('12445', 'RO67469', '67469')]);
        $this->assertStringContainsString('<Cod>12445</Cod>', $xml);
    }

    public function testClientCodFallsBackToFiscalCode(): void
    {
        $xml = $this->service->generateClientsXml([$this->makeClient(null, 'RO67469', '67469')]);
        $this->assertStringContainsString('<Cod>RO67469</Cod>', $xml);
    }

    public function testClientCodFallsBackToUuidNotRowIndex(): void
    {
        $client = $this->makeClient(null, null, null);
        $xml = $this->service->generateClientsXml([$client]);

        // No imported code and no fiscal code → stable UUID, never the row index "1".
        $this->assertStringContainsString('<Cod>' . $client->getId()->toRfc4122() . '</Cod>', $xml);
        $this->assertStringNotContainsString('<Cod>1</Cod>', $xml);
    }

    public function testCodlessClientsGetDistinctCodes(): void
    {
        // Two clients with no code/CIF must not collide on Cod (the old row-index
        // fallback produced 1, 2, ... which clashed with real imported codes).
        $xml = $this->service->generateClientsXml([
            $this->makeClient(null, null, null),
            $this->makeClient(null, null, null),
        ]);

        preg_match_all('/<Cod>([^<]*)<\/Cod>/', $xml, $m);
        $this->assertCount(2, $m[1]);
        $this->assertNotSame($m[1][0], $m[1][1], 'Code-less clients must get distinct Cod values');
    }

    public function testLiteralZeroClientCodeHonoured(): void
    {
        $xml = $this->service->generateClientsXml([$this->makeClient('0', null, null)]);
        $this->assertStringContainsString('<Cod>0</Cod>', $xml);
    }
}
