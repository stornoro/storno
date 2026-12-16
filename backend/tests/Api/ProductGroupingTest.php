<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Company;
use App\Service\Product\GroupingProductMatcher;
use App\Service\Product\ProductLine;
use App\Service\Product\ProductMatcherInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Lines that differ only by their period end on one product; a split sticks for later invoices.
 */
class ProductGroupingTest extends ApiTestCase
{
    private string $companyId;
    /** @var list<string> */
    private array $invoiceIds = [];
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
        $this->tag = (string) random_int(1000000000, 9999999999);
    }

    protected function tearDown(): void
    {
        $conn = $this->conn();
        $products = $conn->fetchFirstColumn('SELECT DISTINCT product_id FROM product_alias WHERE company_id = ? AND name LIKE ?', [$this->companyId, '%' . $this->tag . '%']);
        $products = [...$products, ...$conn->fetchFirstColumn('SELECT id FROM product WHERE company_id = ? AND name LIKE ?', [$this->companyId, '%' . $this->tag . '%'])];
        foreach ($this->invoiceIds as $id) {
            $conn->executeStatement('DELETE FROM document_event WHERE invoice_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM invoice_line WHERE invoice_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM invoice WHERE id = ?', [$id]);
        }
        foreach (array_unique($products) as $id) {
            $conn->executeStatement('DELETE FROM invoice_line WHERE product_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM product_alias WHERE product_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM product WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function headers(): array
    {
        return ['X-Company' => $this->companyId];
    }

    /** @param list<string> $texts */
    private function invoice(array $texts): string
    {
        $lines = array_map(static fn (string $t): array => [
            'description' => $t, 'quantity' => '1.00', 'unitOfMeasure' => 'luna', 'unitPrice' => '50.00',
            'vatRate' => '21.00', 'vatCategoryCode' => 'S', 'discount' => '0.00', 'discountPercent' => '0.00',
        ], $texts);
        $data = $this->apiPost('/api/v1/invoices', [
            'documentType' => 'invoice', 'issueDate' => '2026-11-14', 'dueDate' => '2026-12-14', 'currency' => 'RON', 'lines' => $lines,
        ], $this->headers());
        $this->assertResponseStatusCodeSame(201);
        $id = ($data['invoice'] ?? $data)['id'];
        $this->invoiceIds[] = $id;

        return $id;
    }

    private function productOf(string $text): string
    {
        return (string) $this->conn()->fetchOne('SELECT product_id FROM invoice_line WHERE description = ? ORDER BY id DESC LIMIT 1', [$text]);
    }

    public function testTheGroupingMatcherIsInUse(): void
    {
        self::assertInstanceOf(GroupingProductMatcher::class, static::getContainer()->get(ProductMatcherInterface::class));
    }

    public function testLinesThatDifferByPeriodShareAProductAndASplitSticks(): void
    {
        $base = "Ab. Cablu TV test cf. {$this->tag} din 15.03.2023 af. ";
        $july = $base . '01.07.2026 - 31.07.2026';
        $october = $base . '01.10.2026 - 31.10.2026';

        $this->invoice([$july]);
        $this->invoice([$october]);
        $product = $this->productOf($july);
        self::assertNotSame('', $product);
        self::assertSame($product, $this->productOf($october));

        $detail = $this->apiGet("/api/v1/products/$product", $this->headers());
        self::assertSame("Ab. Cablu TV test cf. {$this->tag} din 15.03.2023", $detail['name']);

        $aliases = $this->apiGet("/api/v1/products/$product/aliases", $this->headers())['data'];
        self::assertCount(2, $aliases);
        self::assertSame([1, 1], array_column($aliases, 'lineCount'));

        $list = $this->apiGet('/api/v1/products?withSummary=1&search=' . urlencode($this->tag), $this->headers());
        self::assertSame(2, $list['nameVariants'][$product]);

        $julyAlias = array_values(array_filter($aliases, static fn (array $a): bool => $a['name'] === $july))[0];
        $split = $this->apiPost("/api/v1/products/$product/aliases/{$julyAlias['id']}/split", [], $this->headers());
        $this->assertResponseStatusCodeSame(201);
        $new = $split['product']['id'];
        self::assertSame(1, $split['movedLines']);
        self::assertSame($july, $split['product']['name']);
        self::assertSame($new, $this->productOf($july));
        self::assertSame($product, $this->productOf($october));

        // The split text keeps going to the new product, other months to the old one.
        $this->invoice([$july]);
        self::assertSame($new, $this->productOf($july));
        $august = $base . '01.08.2026 - 31.08.2026';
        $this->invoice([$august]);
        self::assertSame($product, $this->productOf($august));

        $newAliases = $this->apiGet("/api/v1/products/$new/aliases", $this->headers())['data'];
        self::assertCount(1, $newAliases);
        self::assertTrue($newAliases[0]['locked']);
        self::assertSame(2, $newAliases[0]['lineCount']);
    }

    public function testALineWithAnotherCodeGetsItsOwnProduct(): void
    {
        $base = "Mentenanta test {$this->tag} ";
        $id = $this->apiPost('/api/v1/invoices', [
            'documentType' => 'invoice', 'issueDate' => '2026-11-14', 'dueDate' => '2026-12-14', 'currency' => 'RON',
            'lines' => [
                ['description' => $base . '07/2026', 'productCode' => "A{$this->tag}", 'quantity' => '1.00', 'unitOfMeasure' => 'luna', 'unitPrice' => '10.00', 'vatRate' => '21.00', 'vatCategoryCode' => 'S'],
                ['description' => $base . '08/2026', 'productCode' => "B{$this->tag}", 'quantity' => '1.00', 'unitOfMeasure' => 'luna', 'unitPrice' => '10.00', 'vatRate' => '21.00', 'vatCategoryCode' => 'S'],
                ['description' => $base . '09/2026', 'quantity' => '1.00', 'unitOfMeasure' => 'luna', 'unitPrice' => '10.00', 'vatRate' => '21.00', 'vatCategoryCode' => 'S'],
            ],
        ], $this->headers());
        $this->assertResponseStatusCodeSame(201);
        $this->invoiceIds[] = ($id['invoice'] ?? $id)['id'];

        $july = $this->productOf($base . '07/2026');
        $august = $this->productOf($base . '08/2026');
        self::assertNotSame($july, $august);
        self::assertSame("A{$this->tag}", $this->conn()->fetchOne('SELECT code FROM product WHERE id = ?', [$july]));
        self::assertSame("B{$this->tag}", $this->conn()->fetchOne('SELECT code FROM product WHERE id = ?', [$august]));
        // A line without a code may join a grouped product, and that product keeps its code.
        self::assertContains($this->productOf($base . '09/2026'), [$july, $august]);
        self::assertSame("A{$this->tag}", $this->conn()->fetchOne('SELECT code FROM product WHERE id = ?', [$july]));
    }

    public function testTwoLinesOfOneInvoiceGetOneProduct(): void
    {
        $gas = "Furnizare gaze naturale {$this->tag}";
        $id = $this->invoice([$gas, $gas]);
        $products = $this->conn()->fetchFirstColumn('SELECT DISTINCT product_id FROM invoice_line WHERE invoice_id = ?', [$id]);
        self::assertCount(1, $products);
    }

    public function testReceivedLinesWithAPeriodAndAContract(): void
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $company = $em->find(Company::class, Uuid::fromString($this->companyId));
        $matcher = static::getContainer()->get(ProductMatcherInterface::class);
        $contract = $this->tag;
        $month = static fn (string $from, string $to): array => [new \DateTimeImmutable($from), new \DateTimeImmutable($to)];

        $resolve = function (string $text, array $period) use ($matcher, $company, $contract): string {
            $line = new ProductLine($text, 'luna', $period[0], $period[1], $contract);
            $product = $matcher->resolve($company, $line, static function ($p): void {
                $p->setDefaultPrice('10.00')->setSource('anaf_sync');
            })->product;

            return $product->getId()->toRfc4122();
        };

        $ids = [];
        foreach ([['01.12.2026 - 31.12.2026', $month('2026-12-01', '2026-12-31')], ['01.11.2026 - 30.11.2026', $month('2026-11-01', '2026-11-30')], ['01.10.2026 - 31.10.2026', $month('2026-10-01', '2026-10-31')]] as [$text, $period]) {
            $ids['tv'][] = $resolve("Ab. Cablu TV, mentenanta si alte servicii cf. $contract din 15.03.2023 af. $text", $period);
            $ids['net'][] = $resolve("Ab. Internet, mentenanta si alte servicii cf. $contract din 15.03.2023 af. $text", $period);
        }
        $ids['reconnect'][] = $resolve("Reconectare neplata cf. $contract din 15.03.2023 af. 23.11.2026 - 23.11.2026", $month('2026-11-23', '2026-11-23'));
        // Nothing was flushed yet: every line of the batch was resolved in one unit of work.
        $em->flush();

        self::assertCount(1, array_unique($ids['tv']));
        self::assertCount(1, array_unique($ids['net']));
        self::assertCount(3, array_unique([$ids['tv'][0], $ids['net'][0], $ids['reconnect'][0]]));
        self::assertSame(3, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM product_alias WHERE product_id = ?', [$ids['tv'][0]]));
        self::assertSame(
            "Ab. Cablu TV, mentenanta si alte servicii cf. $contract din 15.03.2023",
            $this->conn()->fetchOne('SELECT name FROM product WHERE id = ?', [$ids['tv'][0]]),
        );
    }
}
