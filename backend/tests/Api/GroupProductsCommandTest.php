<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Product;
use App\Entity\Supplier;
use App\Entity\SupplierProductMapping;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:products:group on a company of its own: a dry run writes nothing, a real run merges, a
 * second run finds nothing left to do.
 */
class GroupProductsCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private Company $company;
    private int $serial = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = self::getContainer()->get(Connection::class);

        $template = $this->em->getRepository(Company::class)->findOneBy([]);
        self::assertNotNull($template, 'fixtures must provide a company');
        $this->company = (new Company())
            ->setOrganization($template->getOrganization())
            ->setName('Grupare produse test ' . bin2hex(random_bytes(3)))
            ->setCif(random_int(10000000, 99999999))
            ->setCity('Bucuresti')
            ->setState('B')
            ->setCountry('RO');
        $this->em->persist($this->company);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $c = $this->company->getId()->toRfc4122();
        $this->conn->executeStatement('DELETE il FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE i.company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM invoice WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_alias WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM supplier_product_mapping WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM supplier WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM product_code_claim WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM company WHERE id = ?', [$c]);
        parent::tearDown();
    }

    /** A product made the old way: named after its first line, source api or anaf_sync. */
    private function product(string $name, string $unit, string $source = 'api', ?string $code = null, string $created = '-1 day'): Product
    {
        $product = (new Product())->setCompany($this->company)->setName($name)->setUnitOfMeasure($unit)->setSource($source)->setCode($code);
        $this->em->persist($product);
        $this->em->flush();
        $this->conn->executeStatement('UPDATE product SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable($created))->format('Y-m-d H:i:s'), $product->getId()->toRfc4122()]);

        return $product;
    }

    private function line(Product $product, string $text, string $unit, string $issued = '2026-11-10', bool $incoming = false): void
    {
        $invoice = (new Invoice())
            ->setCompany($this->company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus(DocumentStatus::ISSUED)
            ->setDirection($incoming ? InvoiceDirection::INCOMING : InvoiceDirection::OUTGOING)
            ->setNumber('GRP' . bin2hex(random_bytes(4)) . (++$this->serial))
            ->setIssueDate(new \DateTimeImmutable($issued))
            ->setDueDate(new \DateTimeImmutable($issued))
            ->setCurrency('RON')
            ->setLanguage('ro')
            ->setSubtotal('10.00')->setVatTotal('0.00')->setTotal('10.00');
        $invoice->addLine((new InvoiceLine())->setPosition(1)->setDescription($text)->setQuantity('1')->setUnitOfMeasure($unit)
            ->setUnitPrice('10.00')->setVatRate('0.00')->setVatAmount('0.00')->setLineTotal('10.00')->setProduct($product));
        $this->em->persist($invoice);
        $this->em->flush();
    }

    /** Every product row, alias row and line link of the company, to compare before and after. */
    private function snapshot(): string
    {
        $c = $this->company->getId()->toRfc4122();

        return json_encode([
            $this->conn->fetchAllAssociative('SELECT id, name, code, match_key, auto_named, auto_coded_at, deleted_at FROM product WHERE company_id = ? ORDER BY id', [$c]),
            $this->conn->fetchAllAssociative('SELECT product_id, name, unit_of_measure, origin, locked FROM product_alias WHERE company_id = ? ORDER BY name', [$c]),
            $this->conn->fetchAllAssociative('SELECT il.id, il.product_id FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE i.company_id = ? ORDER BY il.id', [$c]),
        ]);
    }

    private function runCommand(bool $dryRun): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:products:group'));
        $tester->execute(['--company' => $this->company->getId()->toRfc4122()] + ($dryRun ? ['--dry-run' => true] : []), ['capture_stderr_separately' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());

        return $tester;
    }

    public function testDryRunThenMergeThenNothingLeft(): void
    {
        $october = $this->product('Chirie octombrie 2026', 'luna', created: '-3 days');
        $this->line($october, 'Chirie octombrie 2026', 'luna', '2026-10-05');
        $this->line($october, 'Chirie octombrie 2026', 'luna', '2026-10-06');
        $november = $this->product('Chirie noiembrie 2026', 'luna');
        $this->line($november, 'Chirie noiembrie 2026', 'luna', '2026-11-05');

        $gasOld = $this->product('Furnizare gaze naturale', 'kwh', 'anaf_sync', created: '-2 days');
        $this->line($gasOld, 'Furnizare gaze naturale', 'kwh');
        $gasNew = $this->product('Furnizare gaze naturale', 'kwh', 'anaf_sync', created: '-2 days +5 seconds');
        $this->line($gasNew, 'Furnizare gaze naturale', 'kwh');

        // Same shape but each carries its own code: never merged.
        $m7 = $this->product('Mentenanta 07/2026', 'luna', code: 'M7');
        $this->line($m7, 'Mentenanta 07/2026', 'luna');
        $m8 = $this->product('Mentenanta 08/2026', 'luna', code: 'M8');

        // The product with a code survives, with its code, though the other has more lines.
        $coded = $this->product('Abonament 07/2026', 'luna', code: 'AB1');
        $this->line($coded, 'Abonament 07/2026', 'luna');
        $plain = $this->product('Abonament 08/2026', 'luna');
        foreach (['2026-08-02', '2026-08-03', '2026-08-04'] as $day) {
            $this->line($plain, 'Abonament 08/2026', 'luna', $day);
        }
        // What a supplier calls the plain one follows it to the survivor.
        $supplier = (new Supplier())->setCompany($this->company)->setName('Furnizor grupare')->setCif('RO' . random_int(10000000, 99999999));
        $this->em->persist($supplier);
        $mapping = new SupplierProductMapping($this->company, $supplier, $plain);
        $mapping->setSupplierCode('ABN-08');
        $this->em->persist($mapping);
        $this->em->flush();

        // The same code and unit is one product, whatever the names.
        $licenceA = $this->product('Licenta antivirus', 'buc', code: 'LIC-1', created: '-5 days');
        $licenceB = $this->product('Antivirus licenta anuala', 'buc', code: 'lic-1');

        // Received only, two months: merged, and the survivor gets the first automatic code.
        $greenNov = $this->product('Certificate verzi facturate in perioada 01.11.2026-30.11.2026', 'mwh', 'anaf_sync', created: '-4 days');
        $this->line($greenNov, 'Certificate verzi facturate in perioada 01.11.2026-30.11.2026', 'mwh', '2026-12-03', true);
        $greenOct = $this->product('Certificate verzi facturate in perioada 01.10.2026-31.10.2026', 'mwh', 'anaf_sync');
        $this->line($greenOct, 'Certificate verzi facturate in perioada 01.10.2026-31.10.2026', 'mwh', '2026-11-03', true);

        // A lone year: two products.
        $w26 = $this->product('Windows 2026', 'buc');
        $w27 = $this->product('Windows 2027', 'buc');

        $before = $this->snapshot();
        $dry = $this->runCommand(true);
        self::assertSame($before, $this->snapshot(), 'a dry run writes nothing');
        self::assertStringContainsString('keep "Chirie octombrie 2026" (2 lines)', $dry->getDisplay());
        self::assertStringContainsString('merge "Chirie noiembrie 2026"', $dry->getDisplay());
        self::assertStringContainsString('name becomes "Chirie"', $dry->getDisplay());
        self::assertStringContainsString('kept apart: different codes "Mentenanta 07/2026" (code M7) / "Mentenanta 08/2026" (code M8)', str_replace(['"Mentenanta 08/2026" (code M8) / "Mentenanta 07/2026" (code M7)'], ['"Mentenanta 07/2026" (code M7) / "Mentenanta 08/2026" (code M8)'], $dry->getDisplay()));
        self::assertStringContainsString('keep "Abonament 07/2026" code AB1 (1 lines)', $dry->getDisplay());
        self::assertStringNotContainsString('Windows', $dry->getDisplay());
        self::assertStringContainsString('code A0001 for "Certificate verzi facturate in perioada 01.11.2026-30.11.2026" (2 texts, received only)', $dry->getDisplay());
        // The outgoing groups get no code.
        self::assertStringNotContainsString('code A0002', $dry->getDisplay());
        self::assertStringContainsString('[products:group]', $dry->getErrorOutput());

        $this->runCommand(false);
        $row = fn (Product $p): array => $this->conn->fetchAssociative('SELECT name, deleted_at FROM product WHERE id = ?', [$p->getId()->toRfc4122()]);
        self::assertSame('Chirie', $row($october)['name']);
        self::assertNotNull($row($november)['deleted_at']);
        self::assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$november->getId()->toRfc4122()]));
        self::assertSame(3, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$october->getId()->toRfc4122()]));
        self::assertSame(2, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM product_alias WHERE product_id = ?', [$october->getId()->toRfc4122()]));
        self::assertNull($row($gasOld)['deleted_at']);
        self::assertNotNull($row($gasNew)['deleted_at']);
        self::assertSame(2, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$gasOld->getId()->toRfc4122()]));
        foreach ([$m7, $m8, $w26, $w27] as $kept) {
            self::assertNull($row($kept)['deleted_at']);
        }
        $codeOf = fn (Product $p): ?string => $this->conn->fetchOne('SELECT code FROM product WHERE id = ?', [$p->getId()->toRfc4122()]);
        self::assertSame('M7', $codeOf($m7));
        self::assertSame('M8', $codeOf($m8));
        self::assertNull($row($coded)['deleted_at']);
        self::assertSame('AB1', $codeOf($coded));
        self::assertSame('Abonament', $row($coded)['name']);
        self::assertNotNull($row($plain)['deleted_at']);
        self::assertSame(4, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE product_id = ?', [$coded->getId()->toRfc4122()]));
        self::assertSame($coded->getId()->toRfc4122(), $this->conn->fetchOne('SELECT product_id FROM supplier_product_mapping WHERE id = ?', [$mapping->getId()->toRfc4122()]));
        self::assertNull($row($licenceA)['deleted_at']);
        self::assertNotNull($row($licenceB)['deleted_at']);
        self::assertSame('LIC-1', $codeOf($licenceA));
        self::assertSame('A0001', $codeOf($greenNov));
        self::assertNotNull($row($greenOct)['deleted_at']);
        self::assertNull($codeOf($october));
        self::assertNull($codeOf($gasOld));

        $after = $this->snapshot();
        $second = $this->runCommand(false);
        self::assertSame($after, $this->snapshot(), 'a second run changes nothing');
        self::assertStringNotContainsString('merge "', $second->getDisplay());
    }

    public function testTextsThatDifferOnlyByCaseKeepTheSurvivorsName(): void
    {
        $title = $this->product('Energie Electrica Activa', 'kwh', 'anaf_sync', created: '-3 days');
        foreach (['2026-08-02', '2026-09-02', '2026-10-02'] as $day) {
            $this->line($title, 'Energie Electrica Activa', 'kwh', $day, true);
        }
        $upper = $this->product('ENERGIE ELECTRICA ACTIVA', 'kwh', 'anaf_sync');
        $this->line($upper, 'ENERGIE ELECTRICA ACTIVA', 'kwh', '2026-11-02', true);

        $shouting = $this->product('TRANSPORT', 'km', created: '-3 days');
        $this->line($shouting, 'TRANSPORT', 'km', '2026-08-02');
        $this->line($shouting, 'TRANSPORT', 'km', '2026-09-02');
        $quiet = $this->product('Transport', 'km');
        $this->line($quiet, 'Transport', 'km', '2026-11-02');

        // The period goes, the case of the survivor's own text stays.
        $green = $this->product('Certificate verzi facturate in perioada 01.10.2026-31.10.2026', 'buc', 'anaf_sync', created: '-3 days');
        $this->line($green, 'Certificate verzi facturate in perioada 01.10.2026-31.10.2026', 'buc', '2026-11-03', true);
        $this->line($green, 'Certificate verzi facturate in perioada 01.10.2026-31.10.2026', 'buc', '2026-11-04', true);
        $greenCaps = $this->product('Certificate Verzi facturate in perioada 01.11.2026-30.11.2026', 'buc', 'anaf_sync');
        $this->line($greenCaps, 'Certificate Verzi facturate in perioada 01.11.2026-30.11.2026', 'buc', '2026-12-03', true);

        $dry = $this->runCommand(true)->getDisplay();
        self::assertStringContainsString('keep "Energie Electrica Activa" (3 lines)', $dry);
        self::assertStringContainsString('keep "TRANSPORT" (2 lines)', $dry);
        self::assertStringNotContainsString('name becomes "ENERGIE', $dry);
        self::assertStringNotContainsString('name becomes "Transport"', $dry);
        self::assertStringContainsString('name becomes "Certificate verzi facturate"', $dry);

        $this->runCommand(false);
        $name = fn (Product $p): string => (string) $this->conn->fetchOne('SELECT name FROM product WHERE id = ?', [$p->getId()->toRfc4122()]);
        self::assertSame('Energie Electrica Activa', $name($title));
        self::assertSame('TRANSPORT', $name($shouting));
        self::assertSame('Certificate verzi facturate', $name($green));
        self::assertNotNull($this->conn->fetchOne('SELECT deleted_at FROM product WHERE id = ?', [$upper->getId()->toRfc4122()]));
    }
}
