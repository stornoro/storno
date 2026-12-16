<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Product;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use App\Service\Product\ProductLine;
use App\Service\Product\ProductMatcherInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The automatic code a product gets when a second line text joins it and it is only bought.
 */
class ProductAutoCodeTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private ProductMatcherInterface $matcher;
    /** @var list<Company> */
    private array $companies = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = self::getContainer()->get(Connection::class);
        $this->matcher = self::getContainer()->get(ProductMatcherInterface::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->companies as $company) {
            $c = $company->getId()->toRfc4122();
            $this->conn->executeStatement('DELETE il FROM invoice_line il JOIN invoice i ON i.id = il.invoice_id WHERE i.company_id = ?', [$c]);
            $this->conn->executeStatement('DELETE FROM invoice WHERE company_id = ?', [$c]);
            $this->conn->executeStatement('DELETE FROM product_alias WHERE company_id = ?', [$c]);
            $this->conn->executeStatement('DELETE FROM product WHERE company_id = ?', [$c]);
            $this->conn->executeStatement('DELETE FROM product_code_claim WHERE company_id = ?', [$c]);
            $this->conn->executeStatement('DELETE FROM company WHERE id = ?', [$c]);
        }
        parent::tearDown();
    }

    private function company(): Company
    {
        $template = $this->em->getRepository(Company::class)->findOneBy([]);
        $company = (new Company())
            ->setOrganization($template->getOrganization())
            ->setName('Coduri automate test ' . bin2hex(random_bytes(3)))
            ->setCif(random_int(10000000, 99999999))
            ->setCity('Bucuresti')
            ->setState('B')
            ->setCountry('RO');
        $this->em->persist($company);
        $this->em->flush();
        $this->companies[] = $company;

        return $company;
    }

    private function resolve(Company $company, string $text, bool $incoming = true): Product
    {
        $product = $this->matcher->resolve($company, new ProductLine($text, 'luna', incoming: $incoming), static function (Product $p): void {
            $p->setDefaultPrice('10.00')->setSource('anaf_sync');
        })->product;
        $this->em->flush();

        return $product;
    }

    private function outgoingLine(Company $company, Product $product): void
    {
        $invoice = (new Invoice())
            ->setCompany($company)->setDocumentType(DocumentType::INVOICE)->setStatus(DocumentStatus::ISSUED)
            ->setDirection(InvoiceDirection::OUTGOING)->setNumber('AC' . bin2hex(random_bytes(5)))
            ->setIssueDate(new \DateTimeImmutable('2026-11-10'))->setDueDate(new \DateTimeImmutable('2026-11-10'))
            ->setCurrency('RON')->setLanguage('ro')->setSubtotal('10.00')->setVatTotal('0.00')->setTotal('10.00');
        $invoice->addLine((new InvoiceLine())->setPosition(1)->setDescription($product->getName())->setQuantity('1')->setUnitOfMeasure('luna')
            ->setUnitPrice('10.00')->setVatRate('0.00')->setVatAmount('0.00')->setLineTotal('10.00')->setProduct($product));
        $this->em->persist($invoice);
        $this->em->flush();
    }

    public function testTheSecondTextOfAReceivedOnlyProductGivesItACode(): void
    {
        $company = $this->company();
        $first = $this->resolve($company, 'Energie electrica 01.10.2026-31.10.2026');
        self::assertNull($first->getCode(), 'one text, no code');

        $second = $this->resolve($company, 'Energie electrica 01.11.2026-30.11.2026');
        self::assertSame($first, $second);
        self::assertSame('A0001', $second->getCode());
        self::assertNotNull($second->getAutoCodedAt());

        // A third text changes nothing.
        $this->resolve($company, 'Energie electrica 01.12.2026-31.12.2026');
        self::assertSame('A0001', $second->getCode());
    }

    public function testNoCodeWhenTheProductIsOnAnOutgoingDocument(): void
    {
        $company = $this->company();
        $product = $this->resolve($company, 'Chirie octombrie 2026');
        $this->outgoingLine($company, $product);
        $this->resolve($company, 'Chirie noiembrie 2026');
        self::assertNull($product->getCode());

        // Sold earlier in the same unit of work, before any flush, counts too.
        $other = $this->matcher->resolve($company, new ProductLine('Paza obiectiv 10.2026', 'luna', incoming: false), static fn () => null)->product;
        $this->matcher->resolve($company, new ProductLine('Paza obiectiv 11.2026', 'luna', incoming: true), static fn () => null);
        self::assertNull($other->getCode());
        $this->em->flush();
    }

    public function testAnExistingCodeIsKept(): void
    {
        $company = $this->company();
        $product = $this->resolve($company, 'Abonament 10/2026');
        $product->setCode('ABN');
        $this->em->flush();
        $this->resolve($company, 'Abonament 11/2026');
        self::assertSame('ABN', $product->getCode());
        self::assertNull($product->getAutoCodedAt());
    }

    public function testCodesAreSequentialPerCompanyAndSkipCodesInUse(): void
    {
        $one = $this->company();
        $two = $this->company();

        $handMade = (new Product())->setCompany($one)->setName('Cod scris de mana')->setCode('A0007')->setSource('manual');
        $this->em->persist($handMade);
        $this->em->flush();

        $this->resolve($one, 'Gaze 10.2026');
        $gas = $this->resolve($one, 'Gaze 11.2026');
        $this->resolve($one, 'Apa rece 10.2026');
        $water = $this->resolve($one, 'Apa rece 11.2026');
        $this->resolve($two, 'Gaze 10.2026');
        $otherGas = $this->resolve($two, 'Gaze 11.2026');

        self::assertSame('A0008', $gas->getCode());
        self::assertSame('A0009', $water->getCode());
        self::assertSame('A0001', $otherGas->getCode());
    }

    public function testACodeTheUserClearedStaysCleared(): void
    {
        $company = $this->company();
        $this->resolve($company, 'Internet 10.2026');
        $product = $this->resolve($company, 'Internet 11.2026');
        self::assertSame('A0001', $product->getCode());

        $product->setCode(null);
        $this->em->flush();
        $this->resolve($company, 'Internet 12.2026');
        self::assertNull($product->getCode());
    }
}
