<?php

namespace App\Tests\Api;

use App\Entity\DeliveryNote;
use App\Entity\PdfTemplateConfig;
use App\Service\DocumentPdfService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * The delivery note PDF ends with the totals of the document, in every template.
 */
class DeliveryNotePdfTotalsTest extends ApiTestCase
{
    public static function templates(): array
    {
        return [['classic'], ['modern'], ['minimal'], ['bold']];
    }

    /** 10 x 200.00 at 19% VAT: subtotal 2000.00, VAT 380.00, total 2380.00. */
    private function createNote(): DeliveryNote
    {
        $this->login();
        $companyId = $this->getFirstCompanyId();
        $response = $this->apiPost('/api/v1/delivery-notes', [
            'issueDate' => '2026-02-23',
            'currency' => 'RON',
            'lines' => [[
                'description' => 'Marfa transport',
                'quantity' => '10.00',
                'unitOfMeasure' => 'buc',
                'unitPrice' => '200.00',
                'vatRate' => '19.00',
                'vatCategoryCode' => 'S',
                'discount' => '0.00',
                'discountPercent' => '0.00',
            ]],
        ], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(201);

        $em = static::getContainer()->get(EntityManagerInterface::class);

        return $em->getRepository(DeliveryNote::class)->find(Uuid::fromString($response['deliveryNote']['id']));
    }

    /** The HTML handed to the PDF converter, built the way generateDeliveryNotePdf builds it. */
    private function renderHtml(DeliveryNote $note, string $slug, bool $hideVat, bool $hidePrices): string
    {
        $config = (new PdfTemplateConfig())->setCompany($note->getCompany())->setTemplateSlug($slug);
        $service = static::getContainer()->get(DocumentPdfService::class);
        $render = new \ReflectionMethod($service, 'renderTemplate');

        return $render->invoke($service, $config, 'aviz', [
            'invoice' => $note,
            'company' => $note->getCompany(),
            'client' => $note->getClient(),
            'config' => $config,
            'logoDataUri' => null,
            'locale' => 'ro',
            'hideVat' => $hideVat,
            'hidePrices' => $hidePrices,
            'hasProductCodes' => false,
            'hasLineDiscounts' => false,
        ]);
    }

    /** The totals block of the page, or '' when the page has none. */
    private function totalsBlock(string $html): string
    {
        return preg_match('~<div class="totals">(.*?)</div>\s*(?=<div class="(?!totals-row)|\{|<table|<p|$)~s', $html, $m)
            ? $m[1]
            : (str_contains($html, '<div class="totals">') ? substr($html, strpos($html, '<div class="totals">'), 1500) : '');
    }

    #[DataProvider('templates')]
    public function testPdfShowsSubtotalVatAndTotal(string $slug): void
    {
        $html = $this->renderHtml($this->createNote(), $slug, hideVat: false, hidePrices: false);
        $totals = $this->totalsBlock($html);

        $this->assertNotSame('', $totals, 'no totals block in the ' . $slug . ' template');
        $this->assertStringContainsString('2.000,00 RON', $totals);
        $this->assertStringContainsString('380,00 RON', $totals);
        $this->assertStringContainsString('2.380,00 RON', $totals);
        $this->assertStringContainsString('totals-row total', $totals);
        // The block is styled, not a run of unformatted text
        $this->assertMatchesRegularExpression('/\.totals-row\.total\s*\{/', $html);
    }

    #[DataProvider('templates')]
    public function testWithoutVatTheSubtotalIsTheLastValue(string $slug): void
    {
        $html = $this->renderHtml($this->createNote(), $slug, hideVat: true, hidePrices: false);
        $totals = $this->totalsBlock($html);

        $this->assertStringContainsString('2.000,00 RON', $totals);
        $this->assertStringNotContainsString('380,00', $totals);
        $this->assertStringNotContainsString('totals-row total', $totals);
    }

    #[DataProvider('templates')]
    public function testWithoutPricesThereAreNoTotals(string $slug): void
    {
        $html = $this->renderHtml($this->createNote(), $slug, hideVat: false, hidePrices: true);

        $this->assertStringNotContainsString('<div class="totals">', $html);
        $this->assertStringNotContainsString('2.380,00', $html);
        $this->assertStringNotContainsString('2.000,00', $html);
    }
}
