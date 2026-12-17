<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\PdfTemplateConfig;
use App\Entity\ProformaInvoice;
use App\Entity\ProformaInvoiceLine;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use App\Repository\BankAccountRepository;
use App\Repository\PdfTemplateConfigRepository;
use App\Service\DocumentPdfService;
use App\Service\EuVatRateService;
use App\Service\ExchangeRateService;
use App\Service\Storage\OrganizationStorageResolver;
use App\Service\WhiteLabelResolver;
use Knp\Snappy\Pdf;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The VAT mentions of Codul fiscal art. 319 alin. (20) lit. l)-o) and the VAT amount in lei on the
 * rendered documents. The real templates and translations are used; Snappy returns the HTML.
 */
class InvoicePdfMentionsTest extends KernelTestCase
{
    private PdfTemplateConfig $config;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->config = new PdfTemplateConfig();
    }

    private function service(): DocumentPdfService
    {
        $configs = $this->createMock(PdfTemplateConfigRepository::class);
        $configs->method('findByCompany')->willReturn($this->config);
        $rates = $this->createMock(ExchangeRateService::class);
        $rates->method('getRate')->willReturn(9.9999); // today's rate must not reach a document
        $rates->method('getInvoiceRate')->willReturnCallback(static fn (Invoice $i) => $i->getExchangeRate() ?? '5.1000');
        $rates->method('getRateValidOn')->willReturn(5.1);
        $snappy = $this->createMock(Pdf::class);
        $snappy->method('getOutputFromHtml')->willReturnArgument(0);

        return new DocumentPdfService(
            self::getContainer()->get('twig'),
            $snappy,
            $configs,
            $this->createMock(BankAccountRepository::class),
            $this->createMock(EuVatRateService::class),
            $rates,
            $this->createMock(FilesystemOperator::class),
            $this->createMock(OrganizationStorageResolver::class),
            $this->createMock(WhiteLabelResolver::class),
            new NullLogger(),
            self::$kernel->getProjectDir(),
        );
    }

    private function document(string $category = 'AE', ?string $type = null, string $language = 'ro', bool $proforma = false, string $vatRate = '0.00'): Invoice|ProformaInvoice
    {
        $company = (new Company())->setName('Firma Exemplu SRL')->setCif(111);
        $client = (new Client())->setName('Client Exemplu SRL')->setCui('222')->setCountry('RO');
        $document = $proforma ? new ProformaInvoice() : (new Invoice())->setDirection(InvoiceDirection::OUTGOING)->setDocumentType(DocumentType::INVOICE);
        $document->setCompany($company);
        $document->setClient($client);
        $document->setNumber('EX0001');
        $document->setIssueDate(new \DateTime('2026-03-09'));
        $document->setCurrency('RON');
        $document->setLanguage($language);
        $document->setInvoiceTypeCode($type);
        $line = $proforma ? new ProformaInvoiceLine() : new InvoiceLine();
        $line->setPosition(1);
        $line->setDescription('Produs exemplu');
        $line->setQuantity('1.00');
        $line->setUnitPrice('100.00');
        $line->setVatRate($vatRate);
        $line->setVatCategoryCode($category);
        $line->setLineTotal('100.00');
        $line->setVatAmount('0.00');
        $document->addLine($line);
        $document->setSubtotal('100.00');
        $document->setTotal('100.00');

        return $document;
    }

    private function render(Invoice|ProformaInvoice $document): string
    {
        $html = $document instanceof Invoice ? $this->service()->generateInvoicePdf($document) : $this->service()->generateProformaPdf($document);

        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5);
    }

    public static function languages(): iterable
    {
        yield 'ro' => ['ro', 'Taxare inversă'];
        yield 'en' => ['en', 'Reverse charge'];
        yield 'de' => ['de', 'Steuerschuldnerschaft des Leistungsempfängers'];
        yield 'fr' => ['fr', 'Autoliquidation'];
    }

    #[DataProvider('languages')]
    public function testEveryTemplateCarriesTheReverseChargeMention(string $language, string $mention): void
    {
        foreach (['classic', 'modern', 'minimal', 'bold'] as $slug) {
            $this->config->setTemplateSlug($slug);
            $creditNote = $this->document(language: $language)->setDocumentType(DocumentType::CREDIT_NOTE);
            foreach (['invoice' => $this->document(language: $language), 'storno' => $creditNote, 'proforma' => $this->document(language: $language, proforma: true)] as $kind => $document) {
                $this->assertSame(1, substr_count($this->render($document), $mention), "$slug $kind $language");
            }
        }
    }

    public static function categories(): iterable
    {
        yield 'standard' => ['S', null, '21.00', null];
        yield 'zero rate' => ['Z', null, '0.00', null];
        yield 'reverse charge type' => ['S', 'reverse_charge', '21.00', 'Taxare inversă'];
        yield 'AE with a rate is S, as in the XML' => ['AE', null, '21.00', null];
        yield 'exempt' => ['E', null, '0.00', 'Scutit de TVA'];
        yield 'art. 311' => ['E', 'services_art_311', '0.00', 'Regimul marjei - agenții de turism'];
        yield 'art. 312' => ['E', 'sales_art_312', '0.00', 'Regimul marjei - bunuri second-hand'];
        yield 'intra-community' => ['K', null, '0.00', 'Livrare intracomunitară scutită de TVA'];
        yield 'export' => ['G', null, '0.00', 'Export în afara UE, scutit de TVA'];
        yield 'not subject' => ['O', null, '0.00', 'Nu se supune TVA'];
    }

    #[DataProvider('categories')]
    public function testMentionFollowsTheCategory(string $category, ?string $type, string $vatRate, ?string $mention): void
    {
        $html = $this->render($this->document($category, $type, vatRate: $vatRate));

        if ($mention === null) {
            $this->assertStringNotContainsString('Mentiuni', $html);
        } else {
            $this->assertStringContainsString($mention, $html);
        }
    }

    public function testAMentionTheUserTypedIsNotRepeated(): void
    {
        $inMentions = $this->document();
        $inMentions->setMentions('Operatiune cu TAXARE INVERSA, art. 331');
        $this->assertStringNotContainsString('Taxare inversă', $this->render($inMentions));

        $inNotes = $this->document();
        $inNotes->setNotes('Se aplică taxare inversă.');
        $this->assertStringNotContainsString('Taxare inversă', $this->render($inNotes));

        // notes hidden by the template settings are not printed, so the mention is still needed
        $this->config->setLabelOverrides(['notes' => ['visible' => false]]);
        $this->assertStringContainsString('Taxare inversă', $this->render($inNotes));
    }

    public function testVatInLeiUsesTheRateOfTheInvoice(): void
    {
        $this->config->setShowVatInRon(true);
        $stored = $this->document('S', vatRate: '21.00');
        $stored->setCurrency('EUR');
        $stored->setVatTotal('21.00');
        $stored->setTotal('121.00');
        $stored->setExchangeRate('5.2000');
        $this->assertStringContainsString('109,20 RON', $this->render($stored));

        $legacy = $this->document('S', vatRate: '21.00');
        $legacy->setCurrency('EUR');
        $legacy->setVatTotal('21.00');
        $this->assertStringContainsString('107,10 RON', $this->render($legacy));

        $proforma = $this->document('S', proforma: true, vatRate: '21.00');
        $proforma->setCurrency('EUR');
        $proforma->setVatTotal('21.00');
        $this->assertStringContainsString('107,10 RON', $this->render($proforma));
    }
}
