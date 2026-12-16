<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Command\Product\AiGroupCommand;
use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Product;
use App\Entity\ProductAlias;
use App\Entity\ProductCategory;
use App\Entity\ProductGroupingSuggestion;
use App\Entity\Supplier;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use App\Service\Product\Ai\ProductAiApplier;
use App\Service\Product\Ai\ProductAiContract;
use App\Service\Product\Ai\ProductAiExporter;
use App\Service\Product\Ai\ProductAiRunStore;
use App\Service\Product\Ai\Provider\ProductAiProviderFactory;
use App\Service\Product\Ai\Provider\ProductAiProviderInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Uid\Uuid;

/**
 * The AI product pass on a company of its own, with fixed answers and a fake provider: no model
 * and no network are called. The pass only stores suggestions; merges go through the accept
 * endpoint, as a user would.
 */
class ProductAiPassTest extends ApiTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private Company $company;
    private string $companyId;
    private int $serial = 0;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $templateId = $this->getFirstCompanyId();
        // One kernel for the whole test: the commands, the endpoint and the fixtures share it.
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = self::getContainer()->get(Connection::class);

        // In the organization of the logged-in user, so the endpoint lets it in.
        $template = $this->em->getRepository(Company::class)->find(Uuid::fromString($templateId));
        self::assertNotNull($template, 'fixtures must provide a company');
        $this->company = (new Company())
            ->setOrganization($template->getOrganization())
            ->setName('AI produse test ' . bin2hex(random_bytes(3)))
            ->setCif(random_int(10000000, 99999999))
            ->setCity('Bucuresti')
            ->setState('B')
            ->setCountry('RO');
        $this->em->persist($this->company);
        $this->em->flush();
        $this->companyId = $this->company->getId()->toRfc4122();
    }

    protected function tearDown(): void
    {
        $c = $this->companyId;
        $this->conn->executeStatement('DELETE il FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE i.company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM invoice WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM client WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_alias WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM supplier_product_mapping WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM supplier WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_category WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_code_claim WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_grouping_suggestion WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_ai_run WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM company WHERE id = ?', [$c]);
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** The test company, managed by the entity manager even after a command reset it. */
    private function company(): Company
    {
        return $this->em->getReference(Company::class, $this->company->getId());
    }

    private function product(string $name, string $unit = 'luna', string $source = 'anaf_sync', ?string $code = null, string $vat = '21.00', bool $autoNamed = true): Product
    {
        $product = (new Product())->setCompany($this->company())->setName($name)->setUnitOfMeasure($unit)->setSource($source)
            ->setCode($code)->setVatRate($vat)->setAutoNamed($autoNamed)->setMatchKey(mb_strtolower($name));
        $this->em->persist($product);
        $this->em->flush();

        return $product;
    }

    private function supplier(string $name): Supplier
    {
        $supplier = (new Supplier())->setCompany($this->company())->setName($name)->setCif('RO' . random_int(10000000, 99999999));
        $this->em->persist($supplier);
        $this->em->flush();

        return $supplier;
    }

    private function line(Product $product, string $text, ?Supplier $supplier = null, string $issued = '2026-11-10', ?string $unit = null, string $total = '10.00'): Invoice
    {
        $invoice = (new Invoice())
            ->setCompany($this->company())
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus(DocumentStatus::ISSUED)
            ->setDirection($supplier ? InvoiceDirection::INCOMING : InvoiceDirection::OUTGOING)
            ->setNumber('AIX' . bin2hex(random_bytes(4)) . (++$this->serial))
            ->setIssueDate(new \DateTimeImmutable($issued))
            ->setDueDate(new \DateTimeImmutable($issued))
            ->setCurrency('RON')
            ->setLanguage('ro')
            ->setSubtotal($total)->setVatTotal('0.00')->setTotal($total);
        if ($supplier) {
            $invoice->setSupplier($supplier)->setSenderName($supplier->getName());
        }
        $invoice->addLine((new InvoiceLine())->setPosition(1)->setDescription($text)->setQuantity('1')->setUnitOfMeasure($unit ?? $product->getUnitOfMeasure())
            ->setUnitPrice($total)->setVatRate('21.00')->setVatAmount('0.00')->setLineTotal($total)->setProduct($product));
        $this->em->persist($invoice);
        $this->em->flush();

        return $invoice;
    }

    private function id(Product $p): string
    {
        return $p->getId()->toRfc4122();
    }

    /** @param array<string, mixed> $answer */
    private function answerFile(array|string $answer): string
    {
        $file = tempnam(sys_get_temp_dir(), 'ai-answer');
        file_put_contents($file, is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE));
        $this->files[] = $file;

        return $file;
    }

    private function apply(array|string $answer, bool $dryRun = false, int $expect = 0): CommandTester
    {
        $tester = new CommandTester((new Application($this->client->getKernel()))->find('app:products:ai-apply'));
        $tester->execute(['--company' => $this->companyId, '--file' => $this->answerFile($answer)] + ($dryRun ? ['--dry-run' => true] : []), ['capture_stderr_separately' => true]);
        self::assertSame($expect, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());

        return $tester;
    }

    /** The suggestion stored for exactly these products, or null. */
    private function suggestion(Product ...$products): ?array
    {
        $row = $this->conn->fetchAssociative(
            'SELECT id, status, confidence, not_applied_reason, product_ids FROM product_grouping_suggestion WHERE company_id = ? AND set_hash = ?',
            [$this->companyId, ProductGroupingSuggestion::hashOf(array_map(fn (Product $p): string => $this->id($p), $products))],
        );

        return $row === false ? null : $row;
    }

    /** POST accept for the suggestion of these products, as the user. */
    private function accept(Product ...$products): array
    {
        $suggestion = $this->suggestion(...$products);
        self::assertNotNull($suggestion, 'a suggestion for these products');
        $result = $this->apiPost('/api/v1/products/grouping-suggestions/' . $suggestion['id'] . '/accept', [], ['X-Company' => $this->companyId]);
        $this->assertResponseIsSuccessful();

        return $result;
    }

    private function openCount(): int
    {
        return (int) $this->conn->fetchOne("SELECT COUNT(*) FROM product_grouping_suggestion WHERE company_id = ? AND status = 'open'", [$this->companyId]);
    }

    /** Every product, alias, line link, category and suggestion of the company. */
    private function snapshot(): string
    {
        $c = $this->companyId;

        return json_encode([
            $this->conn->fetchAllAssociative('SELECT id, name, code, category_id, auto_named, auto_coded_at, deleted_at FROM product WHERE company_id = ? ORDER BY id', [$c]),
            $this->conn->fetchAllAssociative('SELECT product_id, name, origin, locked FROM product_alias WHERE company_id = ? ORDER BY name', [$c]),
            $this->conn->fetchAllAssociative('SELECT il.id, il.product_id FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE i.company_id = ? ORDER BY il.id', [$c]),
            $this->conn->fetchAllAssociative('SELECT name FROM product_category WHERE company_id = ? ORDER BY name', [$c]),
            $this->conn->fetchAllAssociative('SELECT set_hash, status, not_applied_reason FROM product_grouping_suggestion WHERE company_id = ? ORDER BY set_hash', [$c]),
        ]);
    }

    private function row(Product $p): array
    {
        return $this->conn->fetchAssociative('SELECT name, code, category_id, deleted_at FROM product WHERE id = ?', [$this->id($p)]);
    }

    public function testExportSendsProductFactsAndNoClientOrInvoiceData(): void
    {
        $telecom = $this->supplier('Furnizor Telecom SA');
        $tv = $this->product('Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023');
        $this->line($tv, 'Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023', $telecom, total: '777.77');
        $this->em->persist(new ProductAlias($this->company(), $tv, 'Ab. Cablu TV cf. 4000000001 af. 01.10.2026', 'luna'));
        $sold = $this->product('Refacturare utilitati Octombrie 2026', 'buc', 'api', code: 'RF-1');
        $client = (new Client())->setCompany($this->company())->setName('Client Secret SRL')->setCui('RO11223344');
        $this->em->persist($client);
        $invoice = $this->line($sold, 'Refacturare utilitati Octombrie 2026', total: '888.88');
        $invoice->setClient($client)->setReceiverName('Client Secret SRL');
        $category = (new ProductCategory())->setCompany($this->company())->setName('Telecomunicații');
        $this->em->persist($category);
        $this->em->flush();

        $tester = new CommandTester((new Application($this->client->getKernel()))->find('app:products:ai-export'));
        $tester->execute(['--company' => $this->companyId], ['capture_stderr_separately' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        $json = $tester->getDisplay();
        $export = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        self::assertSame(['batch', 'batches', 'hasMore', 'categories', 'products'], array_keys($export));
        self::assertSame(1, $export['batches']);
        self::assertFalse($export['hasMore']);
        self::assertSame(['Telecomunicații'], $export['categories']);
        $byId = array_column($export['products'], null, 'id');
        self::assertSame(['id', 'name', 'aliases', 'unit', 'vatRate', 'defaultPrice', 'currency', 'code', 'sold', 'suppliers', 'category'], array_keys($byId[$this->id($tv)]));
        self::assertSame(['Furnizor Telecom SA'], $byId[$this->id($tv)]['suppliers']);
        self::assertSame(['Ab. Cablu TV cf. 4000000001 af. 01.10.2026'], $byId[$this->id($tv)]['aliases']);
        self::assertFalse($byId[$this->id($tv)]['sold']);
        self::assertTrue($byId[$this->id($sold)]['sold']);
        self::assertSame('RF-1', $byId[$this->id($sold)]['code']);
        self::assertSame([], $byId[$this->id($sold)]['suppliers']);

        foreach (['Client Secret', 'RO11223344', $invoice->getNumber(), '777.77', '888.88', $telecom->getCif(), $this->company->getName()] as $secret) {
            self::assertStringNotContainsString((string) $secret, $json);
        }
        self::assertStringContainsString('[products:ai-export]', $tester->getErrorOutput());

        // --limit splits; the batch number says which part, and hasMore that there is more.
        $tester->execute(['--company' => $this->companyId, '--limit' => '1', '--batch' => '1'], ['capture_stderr_separately' => true]);
        $first = json_decode($tester->getDisplay(), true);
        self::assertSame(2, $first['batches']);
        self::assertTrue($first['hasMore']);
        self::assertCount(1, $first['products']);
    }

    public function testSinceKeepsChangedProductsAndTheirSupplierNeighbours(): void
    {
        $telecom = $this->supplier('Furnizor Telecom SA');
        $energy = $this->supplier('Furnizor Energie SA');
        $old = $this->product('Ab. Cablu TV vechi');
        $this->line($old, 'Ab. Cablu TV vechi', $telecom);
        $new = $this->product('Ab. Cablu TV nou');
        $this->line($new, 'Ab. Cablu TV nou', $telecom);
        $other = $this->product('Energie electrica');
        $this->line($other, 'Energie electrica', $energy);
        $this->conn->executeStatement('UPDATE product SET created_at = ?, updated_at = NULL WHERE company_id = ?', ['2026-01-01 00:00:00', $this->companyId]);
        $this->conn->executeStatement('UPDATE product SET created_at = NOW() WHERE id = ?', [$this->id($new)]);

        $batches = self::getContainer()->get(ProductAiExporter::class)->batches($this->companyId, new \DateTimeImmutable('-1 hour'), 150);
        $ids = array_column($batches[0] ?? [], 'id');
        sort($ids);
        $expected = [$this->id($old), $this->id($new)];
        sort($expected);
        self::assertSame($expected, $ids, 'the changed product and the one sharing its supplier, not the other supplier');
    }

    public function testGoodAnswerOnlySuggestsAndAcceptMerges(): void
    {
        $telecom = $this->supplier('Furnizor Telecom SA');
        // Cable TV: both named by the matcher; once accepted, the survivor has more lines and gets the proposed name and the next code.
        $tv = $this->product('Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023');
        $this->line($tv, 'Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023', $telecom, '2026-10-02');
        $this->line($tv, 'Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023', $telecom, '2026-11-02');
        $tvOld = $this->product('Ab. Cablu TV, mentenanta, servicii accesorii si asociate cf. 4000000001 din 15.03.2023 af. 01.01.202');
        $this->line($tvOld, 'Ab. Cablu TV, mentenanta, servicii accesorii si asociate cf. 4000000001 din 15.03.2023 af. 01.01.202', $telecom, '2025-01-05');
        $this->em->persist(new ProductAlias($this->company(), $tvOld, 'Ab. Cablu TV vechi af. 01.01.2025', 'luna'));
        $this->em->flush();
        // Internet: once accepted, the coded product survives with its code and its own name (named by the user).
        $net = $this->product('Internet fibra', code: 'INT-1', autoNamed: false);
        $this->line($net, 'Ab. Internet, mentenanta si alte servicii cf. 4000000001', $telecom);
        $netOld = $this->product('Ab. Internet, mentenanta, servicii accesorii', autoNamed: false);
        foreach (['2025-01-05', '2025-02-05', '2025-03-05'] as $day) {
            $this->line($netOld, 'Ab. Internet, mentenanta, servicii accesorii', $telecom, $day);
        }

        $answer = ['groups' => [
            ['productIds' => [$this->id($tv), $this->id($tvOld)], 'name' => 'Abonament Cablu TV cf. 4000000001', 'confidence' => 0.95, 'reason' => 'Same subscription.'],
            ['productIds' => [$this->id($netOld), strtoupper($this->id($net))], 'name' => 'Abonament Internet', 'confidence' => 0.92, 'reason' => 'Same subscription.'],
        ], 'categories' => []];

        $before = $this->snapshot();
        $dry = $this->apply($answer, true);
        self::assertSame($before, $this->snapshot(), 'a dry run writes nothing');
        self::assertStringContainsString('Dry run: 2 groups to store as suggestions', $dry->getDisplay());

        // The pass stores two open suggestions and changes no product, line or alias.
        $products = fn (): string => json_encode([
            $this->conn->fetchAllAssociative('SELECT id, name, code, deleted_at FROM product WHERE company_id = ? ORDER BY id', [$this->companyId]),
            $this->conn->fetchAllAssociative('SELECT product_id, name, origin FROM product_alias WHERE company_id = ? ORDER BY name', [$this->companyId]),
            $this->conn->fetchAllAssociative('SELECT il.id, il.product_id FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE i.company_id = ? ORDER BY il.id', [$this->companyId]),
        ]);
        $productsBefore = $products();
        $run = $this->apply($answer);
        self::assertStringContainsString('[products:ai-apply]', $run->getErrorOutput());
        self::assertStringContainsString('2 groups stored as suggestions', $run->getDisplay());
        self::assertSame($productsBefore, $products(), 'nothing is merged by the pass');
        self::assertSame(2, $this->openCount());
        self::assertSame('', $this->suggestion($tv, $tvOld)['not_applied_reason'], 'same unit, VAT and supplier: no failed check');
        self::assertSame('0.950', $this->suggestion($tv, $tvOld)['confidence']);

        $after = $this->snapshot();
        $second = $this->apply($answer);
        self::assertSame($after, $this->snapshot(), 'the same answer twice stores nothing new');
        self::assertStringContainsString('already open', $second->getDisplay());
        self::assertStringContainsString('0 groups stored as suggestions', $second->getDisplay());

        // Accepting through the endpoint does the merge.
        $result = $this->accept($tv, $tvOld);
        self::assertSame($this->id($tv), $result['productId']);
        self::assertSame([$this->id($tvOld)], $result['mergedProductIds']);
        self::assertSame('A0001', $result['code']);
        self::assertNull($this->row($tv)['deleted_at']);
        self::assertNotNull($this->row($tvOld)['deleted_at']);
        self::assertSame('Abonament Cablu TV cf. 4000000001', $this->row($tv)['name']);
        self::assertSame('A0001', $this->row($tv)['code'], 'received only, two texts: the next automatic code');
        self::assertSame(3, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$this->id($tv)]));
        // The aliases of the merged product move to the survivor with origin manual: the user decided.
        self::assertSame([$this->id($tv), ProductAlias::ORIGIN_MANUAL], array_values($this->conn->fetchAssociative('SELECT product_id, origin FROM product_alias WHERE name = ? AND company_id = ?', ['Ab. Cablu TV vechi af. 01.01.2025', $this->companyId])));
        self::assertSame('accepted', $this->suggestion($tv, $tvOld)['status']);

        $result = $this->accept($net, $netOld);
        self::assertSame($this->id($net), $result['productId']);
        self::assertNull($result['name'], 'a name the user set is kept');
        self::assertNull($this->row($net)['deleted_at']);
        self::assertNotNull($this->row($netOld)['deleted_at']);
        self::assertSame('Internet fibra', $this->row($net)['name']);
        self::assertSame('INT-1', $this->row($net)['code']);
        self::assertSame(4, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$this->id($net)]));
        self::assertSame(0, $this->openCount());

        // The answer again: both sets are decided, nothing is stored or merged.
        $after = $this->snapshot();
        $this->apply($answer);
        self::assertSame($after, $this->snapshot());
    }

    public function testPairsWithTheSameReferenceNameBecomeOneGroupAndAutomaticCodesDoNotKeepThemApart(): void
    {
        $telecom = $this->supplier('Furnizor Telecom SA');
        $names = [
            'Ab. Cablu TV, mentenanta si alte servicii cf. 4000000001 din 15.03.2023',
            'Ab. Cablu TV, mentenanta, servicii accesorii si asociate cf. 4000000001 din 15.03.2023 af. 01.04.202',
            'Ab. Cablu TV, mentenanta, servicii accesorii si asociate cf. 4000000001 din 15.03.2023 af. 01.01.202',
            'Ab. Cablu TV, mentenanta, servicii accesorii si asociate cf. 4000000001 din 15.03.2023 af. 01.02.202',
        ];
        $p = [];
        foreach ($names as $i => $name) {
            $p[$i] = $this->product($name);
            $this->line($p[$i], $name, $telecom, '2026-0' . ($i + 1) . '-02');
        }
        $this->line($p[0], $names[0], $telecom, '2026-11-02');
        // The first two carry codes the app gave them, as after app:products:group.
        foreach ([0 => 'A0006', 1 => 'A0003'] as $i => $code) {
            $this->conn->executeStatement('UPDATE product SET code = ?, auto_coded_at = NOW() WHERE id = ?', [$code, $this->id($p[$i])]);
        }
        // Two rentals the model named alike, with no reference number in the name: they stay two groups.
        $rent = [];
        foreach (['Chirie spatiu A ianuarie', 'Chirie spatiu A februarie', 'Chirie spatiu B ianuarie', 'Chirie spatiu B februarie'] as $i => $name) {
            $rent[$i] = $this->product($name);
            $this->line($rent[$i], $name, $telecom);
        }

        $tester = new CommandTester((new Application($this->client->getKernel()))->find('app:products:ai-export'));
        $tester->execute(['--company' => $this->companyId], ['capture_stderr_separately' => true]);
        $export = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        foreach ($export['products'] as $row) {
            if (in_array($row['id'], [$this->id($p[0]), $this->id($p[1])], true)) {
                self::assertNull($row['code'], 'an automatic code is not sent to the model');
            }
        }

        $name = 'Abonament Cablu TV, mentenanță și servicii asociate cf. 4000000001';
        $run = $this->apply(['groups' => [
            ['productIds' => [$this->id($p[0]), $this->id($p[1])], 'name' => $name, 'confidence' => 0.95, 'reason' => 'Same subscription.'],
            ['productIds' => [$this->id($p[2]), $this->id($p[3])], 'name' => $name, 'confidence' => 0.93, 'reason' => 'Same subscription.'],
            ['productIds' => [$this->id($rent[0]), $this->id($rent[1])], 'name' => 'Chirie', 'confidence' => 0.95, 'reason' => 'Same rental.'],
            ['productIds' => [$this->id($rent[2]), $this->id($rent[3])], 'name' => 'Chirie', 'confidence' => 0.95, 'reason' => 'Same rental.'],
        ], 'categories' => []]);
        self::assertStringContainsString('3 groups stored as suggestions', $run->getDisplay());
        self::assertSame(3, $this->openCount());

        $joined = $this->suggestion(...$p);
        self::assertNotNull($joined, 'the two pairs with the same reference name are one suggestion');
        self::assertCount(4, json_decode($joined['product_ids'], true));
        self::assertSame('', $joined['not_applied_reason'], 'automatic codes do not count as different codes');
        self::assertSame('0.930', $joined['confidence'], 'the lowest confidence of the parts');
        self::assertNotNull($this->suggestion($rent[0], $rent[1]), 'the rentals stay two suggestions');
        self::assertNotNull($this->suggestion($rent[2], $rent[3]));
        foreach ([...$p, ...$rent] as $x) {
            self::assertNull($this->row($x)['deleted_at'], 'nothing is merged by the pass');
        }

        // Accepted: four wordings, one product, the one with the most lines, with its code.
        $result = $this->accept(...$p);
        self::assertSame($this->id($p[0]), $result['productId']);
        $alive = array_values(array_filter($p, fn (Product $x): bool => $this->row($x)['deleted_at'] === null));
        self::assertCount(1, $alive);
        self::assertSame('A0006', $this->row($p[0])['code']);
        self::assertSame(5, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$this->id($p[0])]));
    }

    public function testEachFailingCheckIsASuggestionOrARejection(): void
    {
        $s1 = $this->supplier('Furnizor Unu SRL');
        $s2 = $this->supplier('Furnizor Doi SRL');
        $unitA = $this->product('Servicii unitate', 'luna');
        $unitB = $this->product('Servicii unitate buc', 'buc');
        $vatA = $this->product('Carte tehnica', 'buc', vat: '21.00');
        $vatB = $this->product('Carte tehnica editia 2', 'buc', vat: '11.00');
        $supA = $this->product('Hartie copiator');
        $this->line($supA, 'Hartie copiator', $s1);
        $supB = $this->product('Hartie copiator A4');
        $this->line($supB, 'Hartie copiator A4', $s2);
        $lockA = $this->product('Mentenanta server');
        $lockB = $this->product('Mentenanta server lunara');
        $this->em->persist((new ProductAlias($this->company(), $lockB, 'Mentenanta server lunara', 'luna', null, ProductAlias::ORIGIN_MANUAL))->setLocked(true));
        $handA = $this->product('Consultanta', source: 'manual', autoNamed: false);
        $handB = $this->product('Consultanta lunara', source: 'manual', autoNamed: false);
        $lowA = $this->product('Chirie birou');
        $lowB = $this->product('Chirie spatiu');
        $codeA = $this->product('Toner negru', 'buc', code: 'T-1');
        $codeB = $this->product('Toner negru XL', 'buc', code: 'T-2');
        $gone = $this->product('Produs sters');
        $kept = $this->product('Produs ramas');
        $kept2 = $this->product('Produs ramas doi');
        $this->conn->executeStatement('UPDATE product SET deleted_at = NOW() WHERE id = ?', [$this->id($gone)]);
        $this->em->flush();

        $g = fn (Product $a, Product|string $b, float $confidence = 0.95): array => [
            'productIds' => [$this->id($a), $b instanceof Product ? $this->id($b) : $b], 'name' => 'Nume', 'confidence' => $confidence, 'reason' => 'test',
        ];
        $answer = ['groups' => [
            $g($unitA, $unitB), $g($vatA, $vatB), $g($supA, $supB), $g($lockA, $lockB), $g($handA, $handB), $g($lowA, $lowB, 0.7),
            $g($codeA, $codeB), $g($kept, $gone), $g($kept2, Uuid::v7()->toRfc4122()),
        ], 'categories' => []];
        $before = $this->snapshot();
        $run = $this->apply($answer);
        self::assertStringContainsString('6 groups stored as suggestions, 3 rejected', $run->getDisplay());

        $reasons = $this->conn->fetchFirstColumn("SELECT not_applied_reason FROM product_grouping_suggestion WHERE company_id = ? AND status = 'open'", [$this->companyId]);
        $all = implode(' | ', $reasons);
        foreach (['units: buc, luna', 'vat: 11.00, 21.00', 'suppliers', 'split: "Mentenanta server lunara"'] as $why) {
            self::assertStringContainsString($why, $all);
        }
        self::assertMatchesRegularExpression('/^kept: "Consultanta( lunara)?" made by the user$/', $this->suggestion($handA, $handB)['not_applied_reason']);
        // A low confidence is not a failed check: it is stored, and the list sorts by it.
        self::assertSame('', $this->suggestion($lowA, $lowB)['not_applied_reason']);
        self::assertSame('0.700', $this->suggestion($lowA, $lowB)['confidence']);
        self::assertStringContainsString('different codes (t-1, t-2)', strtolower($run->getDisplay()));
        self::assertStringContainsString('"Produs sters" is deleted', $run->getDisplay());
        self::assertStringContainsString('is not a product of this company', $run->getDisplay());
        foreach ([$unitA, $unitB, $vatA, $vatB, $supA, $supB, $lockA, $lockB, $handA, $handB, $lowA, $lowB, $codeA, $codeB, $kept] as $p) {
            self::assertNull($this->row($p)['deleted_at'], $p->getName() . ' is not merged');
        }

        // A product with no received line has no suppliers, so it matches either side.
        $noSupplier = $this->product('Hartie copiator (stoc)');
        $this->apply(['groups' => [$g($supA, $noSupplier)], 'categories' => []]);
        self::assertSame('', $this->suggestion($supA, $noSupplier)['not_applied_reason']);
        self::assertNull($this->row($noSupplier)['deleted_at']);
        self::assertNotSame($before, $this->snapshot());
    }

    public function testMalformedAnswersAreRejectedWhole(): void
    {
        $a = $this->product('Abonament A');
        $b = $this->product('Abonament B');
        $good = ['productIds' => [$this->id($a), $this->id($b)], 'name' => 'Abonament', 'confidence' => 0.99, 'reason' => 'x'];
        $before = $this->snapshot();

        $cases = [
            'not json' => ['{"groups": [', 'not valid JSON'],
            'no categories' => [['groups' => [$good]], 'missing "categories"'],
            'one id' => [['groups' => [array_merge($good, ['productIds' => [$this->id($a)]])], 'categories' => []], 'needs 2 or more different ids'],
            'confidence' => [['groups' => [array_merge($good, ['confidence' => 1.5])], 'categories' => []], 'must be from 0 to 1'],
            'extra key' => [['groups' => [array_merge($good, ['survivor' => 'x'])], 'categories' => []], 'unknown key "survivor"'],
            'not an id' => [['groups' => [array_merge($good, ['productIds' => ['a1', 'a2']])], 'categories' => []], 'is not a product id'],
            'twice' => [['groups' => [$good, $good], 'categories' => []], 'is also in groups[0]'],
            'string confidence' => [['groups' => [], 'categories' => [['productId' => $this->id($a), 'category' => 'X', 'confidence' => '0.9']]], '$.categories[0].confidence: must be a number'],
        ];
        foreach ($cases as $label => [$answer, $message]) {
            $tester = $this->apply($answer, expect: 1);
            self::assertStringContainsString('nothing was applied', $tester->getErrorOutput(), $label);
            self::assertStringContainsString($message, $tester->getErrorOutput(), $label);
        }
        self::assertSame($before, $this->snapshot(), 'a rejected answer writes nothing');

        // The same answer in a code fence is read.
        $this->apply("```json\n" . json_encode(['groups' => [$good], 'categories' => []]) . "\n```");
        self::assertSame('open', $this->suggestion($a, $b)['status']);
    }

    public function testCategoriesMatchExistingAndCreateUpToTheCap(): void
    {
        $existing = (new ProductCategory())->setCompany($this->company())->setName('Telecomunicații');
        $this->em->persist($existing);
        $this->em->flush();
        $tv = $this->product('Ab. Cablu TV');
        $sure = $this->product('Deja in categorie');
        $other = (new ProductCategory())->setCompany($this->company())->setName('Altele');
        $this->em->persist($other);
        $sure->setCategory($other);
        $unsure = $this->product('Nesigur');
        $many = [];
        for ($i = 1; $i <= 13; ++$i) {
            $many[] = $this->product('Produs ' . $i);
        }
        $this->em->flush();

        $categories = [
            ['productId' => $this->id($tv), 'category' => 'TELECOMUNICATII', 'confidence' => 0.9],
            ['productId' => $this->id($sure), 'category' => 'Telecomunicații', 'confidence' => 0.99],
            ['productId' => $this->id($unsure), 'category' => 'Ceva nou', 'confidence' => 0.5],
        ];
        foreach ($many as $i => $p) {
            $categories[] = ['productId' => $this->id($p), 'category' => 'Categoria ' . ($i + 1), 'confidence' => 0.85];
        }
        $run = $this->apply(['groups' => [], 'categories' => $categories]);

        self::assertSame($existing->getId()->toRfc4122(), $this->row($tv)['category_id'], 'matched without case and diacritics');
        self::assertSame($other->getId()->toRfc4122(), $this->row($sure)['category_id'], 'a product with a category keeps it');
        self::assertNull($this->row($unsure)['category_id'], 'below 0.8 is not applied');
        self::assertSame(14, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM product_category WHERE company_id = ?', [$this->companyId]));
        self::assertNull($this->row($many[12])['category_id']);
        self::assertNotNull($this->row($many[11])['category_id']);
        self::assertStringContainsString('13 products given a category, 12 categories created, 1 skipped over the limit of 12', $run->getDisplay());

        $after = $this->snapshot();
        $this->apply(['groups' => [], 'categories' => array_slice($categories, 0, 12)]);
        self::assertSame($after, $this->snapshot(), 'a second run changes nothing');
    }

    public function testAiGroupUsesTheProviderAndRecordsTheRun(): void
    {
        $telecom = $this->supplier('Furnizor Telecom SA');
        $a = $this->product('Refacturare utilitati Septembrie 2026 (Tele 51,20; Gazul 40,10 + 2,05)', 'buc');
        $this->line($a, 'Refacturare utilitati Septembrie 2026 (Tele 51,20; Gazul 40,10 + 2,05)');
        $b = $this->product('Refacturare utilitati Octombrie 2026 (Tele 52,30; Gazul 44,75)', 'buc');
        $this->line($b, 'Refacturare utilitati Octombrie 2026 (Tele 52,30; Gazul 44,75)');
        $c = $this->product('Ab. Internet');
        $this->line($c, 'Ab. Internet', $telecom);

        $provider = new class([$this->id($a), $this->id($b)]) implements ProductAiProviderInterface {
            public array $calls = [];

            public function __construct(private readonly array $ids)
            {
            }

            public function name(): string
            {
                return 'fake (test)';
            }

            public function complete(string $system, string $user): string
            {
                $this->calls[] = [$system, json_decode($user, true)];

                return json_encode(['groups' => [['productIds' => $this->ids, 'name' => 'Refacturare utilități', 'confidence' => 0.93, 'reason' => 'Monthly re-invoicing.']], 'categories' => []]);
            }
        };

        $tester = $this->groupCommand($provider, ['--company' => $this->companyId]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertCount(1, $provider->calls);
        self::assertSame(self::getContainer()->get(ProductAiContract::class)->prompt(), $provider->calls[0][0]);
        self::assertCount(3, $provider->calls[0][1]['products']);
        self::assertStringContainsString('fake (test)', $tester->getErrorOutput());
        self::assertStringContainsString('1 groups stored as suggestions', $tester->getDisplay());
        self::assertSame('open', $this->suggestion($a, $b)['status']);
        self::assertNull($this->row($a)['deleted_at']);
        self::assertNull($this->row($b)['deleted_at']);
        self::assertNotNull(self::getContainer()->get(ProductAiRunStore::class)->lastRun($this->companyId));
    }

    public function testAiGroupWithoutProviderSaysSoAndExitsCleanly(): void
    {
        $this->product('Ceva');
        $before = $this->snapshot();
        $tester = $this->groupCommand(null, ['--company' => $this->companyId]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(ProductAiProviderFactory::NONE_SET . "\n", $tester->getDisplay());
        self::assertSame($before, $this->snapshot());
        self::assertNull(self::getContainer()->get(ProductAiRunStore::class)->lastRun($this->companyId));
    }

    private function groupCommand(?ProductAiProviderInterface $provider, array $args): CommandTester
    {
        $container = self::getContainer();
        $factory = new class($provider, $container->get(ProductAiContract::class)) extends ProductAiProviderFactory {
            public function __construct(private readonly ?ProductAiProviderInterface $fake, ProductAiContract $contract)
            {
                parent::__construct(new MockHttpClient(), new NullLogger(), $contract);
            }

            public function create(): ?ProductAiProviderInterface
            {
                return $this->fake;
            }
        };
        $command = new AiGroupCommand(
            $this->em, $factory, $container->get(ProductAiExporter::class), $container->get(ProductAiContract::class),
            $container->get(ProductAiApplier::class), $container->get(ProductAiRunStore::class),
        );
        $command->setName('app:products:ai-group');
        $tester = new CommandTester($command);
        $tester->execute($args, ['capture_stderr_separately' => true]);

        return $tester;
    }
}
