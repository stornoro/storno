<?php

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Product;
use App\Entity\Supplier;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The product page: sales and purchases of one product, read from the invoice lines linked to it.
 */
class ProductInsightsTest extends ApiTestCase
{
    private string $companyId;
    private int $serial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
    }

    /** The kernel is rebuilt after every request, so the entity manager is looked up each time. */
    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function company(): Company
    {
        return $this->em()->find(Company::class, Uuid::fromString($this->companyId));
    }

    private function headers(): array
    {
        return ['X-Company' => $this->companyId];
    }

    private function monthStart(int $monthsAgo): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('first day of this month'))->setTime(0, 0)->modify("-$monthsAgo months");
    }

    private function product(): Product
    {
        $product = (new Product())->setCompany($this->company())->setName('Mentenanta test ' . uniqid())->setUnitOfMeasure('luna')->setDefaultPrice('1500.00')->setSource('manual');
        $this->em()->persist($product);
        $this->em()->flush();

        return $product;
    }

    private function client(): Client
    {
        $cui = (string) random_int(10000000, 99999999);
        $client = (new Client())->setCompany($this->company())->setType('company')->setName('Client Produs ' . $cui . ' SRL')->setCui($cui)->setCountry('RO');
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    private function supplier(): Supplier
    {
        $cif = (string) random_int(10000000, 99999999);
        $supplier = (new Supplier())->setCompany($this->company())->setName('Furnizor Produs ' . $cif . ' SRL')->setCif($cif);
        $this->em()->persist($supplier);
        $this->em()->flush();

        return $supplier;
    }

    /** One invoice with one line; the line is linked to $product unless it is null. */
    private function invoice(Supplier|Client $party, ?Product $product, \DateTimeImmutable $issueDate, string $quantity, string $unitPrice, ?DocumentStatus $status = null): Invoice
    {
        $incoming = $party instanceof Supplier;
        $company = $this->company();
        $party = $this->em()->find($party::class, $party->getId());
        $invoice = (new Invoice())
            ->setCompany($company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus($status ?? ($incoming ? DocumentStatus::SYNCED : DocumentStatus::ISSUED))
            ->setDirection($incoming ? InvoiceDirection::INCOMING : InvoiceDirection::OUTGOING)
            ->setNumber('PRD' . substr(md5(uniqid('', true)), 0, 8) . (++$this->serial))
            ->setIssueDate($issueDate)
            ->setDueDate($issueDate->modify('+10 days'))
            ->setCurrency('RON')
            ->setLanguage('ro');
        if ($incoming) {
            $invoice->setSupplier($party)->setSenderCif($party->getCif())->setSenderName($party->getName())->setReceiverName($company->getName());
        } else {
            $invoice->setClient($party)->setReceiverCif($party->getCui())->setReceiverName($party->getName())->setSenderName($company->getName());
        }

        $lineTotal = bcmul($quantity, $unitPrice, 2);
        $vat = bcmul($lineTotal, '0.21', 2);
        $line = (new InvoiceLine())
            ->setPosition(1)
            ->setDescription('Mentenanta ' . $issueDate->format('m/Y'))
            ->setQuantity($quantity)
            ->setUnitOfMeasure('luna')
            ->setUnitPrice($unitPrice)
            ->setVatRate('21.00')
            ->setVatAmount($vat)
            ->setLineTotal($lineTotal);
        if ($product) {
            $line->setProduct($this->em()->find(Product::class, $product->getId()));
        }
        $invoice->addLine($line);
        $invoice->setSubtotal($lineTotal)->setVatTotal($vat)->setTotal(bcadd($lineTotal, $vat, 2));

        $this->em()->persist($invoice);
        $this->em()->flush();

        return $invoice;
    }

    public function testSalesAndPurchasesOfOneProduct(): void
    {
        $product = $this->product();
        $alfa = $this->client();
        $brio = $this->client();
        $supplier = $this->supplier();

        $this->invoice($alfa, $product, $this->monthStart(0)->modify('+1 day'), '1', '1500.00');
        $this->invoice($alfa, $product, $this->monthStart(1)->modify('+1 day'), '2', '1500.00');
        $this->invoice($brio, $product, $this->monthStart(1)->modify('+2 days'), '1', '1500.00');
        // A correction lowers the month it is issued in.
        $this->invoice($brio, $product, $this->monthStart(1)->modify('+3 days'), '-1', '1500.00');
        // None of these count: older than the window, a draft, a line without the link.
        $this->invoice($alfa, $product, $this->monthStart(13), '1', '1500.00');
        $this->invoice($alfa, $product, $this->monthStart(0), '1', '1500.00', DocumentStatus::DRAFT);
        $this->invoice($alfa, null, $this->monthStart(0), '1', '1500.00');
        $this->invoice($supplier, $product, $this->monthStart(2), '4', '100.00');

        $id = $product->getId()->toRfc4122();
        $data = $this->apiGet("/api/v1/products/$id/insights", $this->headers());
        $this->assertResponseStatusCodeSame(200);

        $sales = $data['sales'];
        $this->assertSame('4500.00', $sales['net']);
        $this->assertSame(4, $sales['invoiceCount']);
        $this->assertSame(2, $sales['partyCount']);
        $this->assertSame([['unit' => 'luna', 'quantity' => 3]], $sales['quantities']);
        $this->assertSame('1500.00', $sales['averageUnitPrice']['amount']);
        $this->assertSame(5, $sales['allTimeInvoiceCount']);
        $this->assertSame($this->monthStart(0)->modify('+1 day')->format('Y-m-d'), $sales['lastInvoiceDate']);
        $this->assertCount(12, $sales['monthly']);
        $this->assertSame('1500.00', $sales['monthly'][11]['net']);
        $this->assertSame('3000.00', $sales['monthly'][10]['net']);
        $this->assertSame($alfa->getName(), $sales['parties'][0]['name']);
        $this->assertSame('4500.00', $sales['parties'][0]['net']);
        $this->assertSame('0.00', $sales['parties'][1]['net']);
        $this->assertSame(0, $sales['otherParties']['count']);

        $this->assertSame('400.00', $data['purchases']['net']);
        $this->assertSame($supplier->getName(), $data['purchases']['parties'][0]['name']);

        $lines = $this->apiGet("/api/v1/products/$id/lines?limit=3", $this->headers());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(6, $lines['total']);
        $this->assertCount(3, $lines['data']);
        $this->assertSame('1500.00', $lines['data'][0]['lineTotal']);

        $incoming = $this->apiGet("/api/v1/products/$id/lines?direction=incoming", $this->headers());
        $this->assertSame(1, $incoming['total']);
        $this->assertSame($supplier->getName(), $incoming['data'][0]['partyName']);

        $found = $this->apiGet("/api/v1/products/$id/lines?search=" . urlencode($brio->getName()), $this->headers());
        $this->assertSame(2, $found['total']);

        // The count the page shows under "used in": every invoice that holds the product, drafts included.
        $usage = $this->apiGet("/api/v1/products/$id/usage", $this->headers());
        $this->assertSame(7, $usage['invoices']);

        // The list page asks for the catalogue counts and the last invoice of each row.
        $list = $this->apiGet('/api/v1/products?withSummary=1&search=' . urlencode($product->getName()), $this->headers());
        $this->assertSame(1, $list['total']);
        $this->assertSame('manual', $list['data'][0]['source']);
        $this->assertSame($this->monthStart(0)->modify('+1 day')->format('Y-m-d'), $list['lastInvoiced'][$id]);
        $this->assertGreaterThanOrEqual(1, $list['counts']['all']);

        $unusedId = $this->product()->getId()->toRfc4122();
        $unused = $this->apiGet('/api/v1/products?unused=1&withSummary=1&limit=200', $this->headers());
        $ids = array_column($unused['data'], 'id');
        $this->assertContains($unusedId, $ids);
        $this->assertNotContains($id, $ids);
        $this->assertSame($unused['total'], $unused['counts']['unused']);
        $this->assertArrayNotHasKey('counts', $this->apiGet('/api/v1/products', $this->headers()));

        $detail = $this->apiGet("/api/v1/products/$id", $this->headers());
        $this->assertTrue($detail['isActive']);
    }

    public function testAProductWithoutLinesIsEmptyNotAnError(): void
    {
        $id = $this->product()->getId()->toRfc4122();
        $data = $this->apiGet("/api/v1/products/$id/insights", $this->headers());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('0.00', $data['sales']['net']);
        $this->assertSame(0, $data['sales']['allTimeInvoiceCount']);
        $this->assertNull($data['sales']['lastInvoiceDate']);
        $this->assertSame([], $data['sales']['parties']);

        $this->apiGet('/api/v1/products/not-a-uuid/insights', $this->headers());
        $this->assertResponseStatusCodeSame(404);
    }
}
