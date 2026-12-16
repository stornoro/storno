<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:efactura:repair-synced-totals on a company of its own: the dry run writes nothing, --apply
 * corrects the invoices nobody touched and leaves the ones with payments for a person.
 */
class RepairSyncedTotalsCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private FilesystemOperator $storage;
    private Company $company;
    private string $dir;
    private int $serial = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = self::getContainer()->get(Connection::class);
        $this->storage = self::getContainer()->get('default.storage');
        $this->dir = 'test-repair-totals-' . bin2hex(random_bytes(4));

        $template = $this->em->getRepository(Company::class)->findOneBy([]);
        self::assertNotNull($template, 'fixtures must provide a company');
        $this->company = (new Company())
            ->setOrganization($template->getOrganization())
            ->setName('Reparare totaluri test ' . bin2hex(random_bytes(3)))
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
        $this->conn->executeStatement('DELETE p FROM payment p JOIN invoice i ON i.id = p.invoice_id WHERE i.company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE e FROM document_event e JOIN invoice i ON i.id = e.invoice_id WHERE i.company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM invoice WHERE company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE FROM company WHERE id = ?', [$c]);
        try {
            $this->storage->deleteDirectory($this->dir);
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testDryRunWritesNothingAndApplyCorrectsOnlyUntouchedInvoices(): void
    {
        // paid in full before it was issued: stored with total 0 and settled by the zero rule
        $prepaid = $this->synced('0.00', '1210.00', '1210.00', '0.00', paidAt: true);
        // carries an older balance: stored too large
        $carried = $this->synced('1510.00', '1210.00', '-300.00', '1510.00');
        // same defect, but somebody already paid the wrong total
        $paid = $this->synced('1510.00', '1210.00', '-300.00', '1510.00');
        $paid->addPayment((new Payment())->setCompany($this->company)->setAmount('1510.00')->setCurrency('RON'));
        $paid->setAmountPaid('1510.00');
        // partial advance, and the rest was paid here: only the advance is missing
        $rest = $this->synced('810.00', '1210.00', '400.00', '810.00');
        $rest->addPayment((new Payment())->setCompany($this->company)->setAmount('810.00')->setCurrency('RON'));
        $rest->setAmountPaid('810.00')->setPaidAt(new \DateTimeImmutable('2026-05-20'))->setPaymentMethod('bank_transfer');
        // a healthy invoice is not even a candidate
        $healthy = $this->synced('1210.00', '1210.00', null, '1210.00');
        $this->em->flush();

        $before = $this->snapshot();
        $dry = $this->runCommand(false);
        self::assertSame(0, $dry->getStatusCode());
        self::assertSame($before, $this->snapshot(), 'a dry run must not write');
        $rows = $this->rows($dry->getDisplay());
        self::assertSame('fix', $rows[$prepaid->getNumber()][0]);
        self::assertSame('1210.00', $rows[$prepaid->getNumber()][7]);
        self::assertSame('1210.00', $rows[$prepaid->getNumber()][8]);
        self::assertSame('fix', $rows[$carried->getNumber()][0]);
        self::assertSame('review', $rows[$paid->getNumber()][0]);
        self::assertSame('fix', $rows[$rest->getNumber()][0]);
        self::assertArrayNotHasKey($healthy->getNumber(), $rows);
        self::assertStringContainsString('Would fix 3, review 1', $dry->getErrorOutput());

        $applied = $this->runCommand(true);
        self::assertSame(0, $applied->getStatusCode());
        $this->em->clear();

        $prepaid = $this->em->find(Invoice::class, $prepaid->getId());
        self::assertSame('1210.00', $prepaid->getTotal());
        self::assertSame('1210.00', $prepaid->getAmountPaid());
        self::assertSame('0.00', $prepaid->getBalance());
        self::assertNotNull($prepaid->getPaidAt());
        self::assertCount(1, $prepaid->getPayments());
        self::assertSame('card', $prepaid->getPayments()->first()->getPaymentMethod());

        $carried = $this->em->find(Invoice::class, $carried->getId());
        self::assertSame('1210.00', $carried->getTotal());
        self::assertSame('0.00', $carried->getAmountPaid());
        self::assertNull($carried->getPaidAt());
        self::assertCount(0, $carried->getPayments());

        $paid = $this->em->find(Invoice::class, $paid->getId());
        self::assertSame('1510.00', $paid->getTotal(), 'an invoice with payments is never written');
        self::assertSame('1510.00', $paid->getAmountPaid());

        $rest = $this->em->find(Invoice::class, $rest->getId());
        self::assertSame('1210.00', $rest->getTotal());
        self::assertSame('1210.00', $rest->getAmountPaid());
        self::assertCount(2, $rest->getPayments());
        self::assertSame('2026-05-20', $rest->getPaidAt()?->format('Y-m-d'), 'the date it was really settled is kept');
        self::assertSame('bank_transfer', $rest->getPaymentMethod());

        // nothing left to correct; the one under review is still reported
        $again = $this->runCommand(true);
        self::assertStringContainsString('Fixed 0, review 1', $again->getErrorOutput());
    }

    public function testMissingXmlIsReportedAndLeftAlone(): void
    {
        $invoice = $this->synced('0.00', '1210.00', '1210.00', '0.00', paidAt: true);
        $this->em->flush();
        $this->storage->delete($invoice->getXmlPath());

        $tester = $this->runCommand(true);
        $rows = $this->rows($tester->getDisplay());
        self::assertSame('no-xml', $rows[$invoice->getNumber()][0]);
        $this->em->clear();
        self::assertSame('0.00', $this->em->find(Invoice::class, $invoice->getId())->getTotal());
    }

    /** A synced invoice as the old parser stored it, with its XML in the archive. */
    private function synced(string $storedTotal, string $taxInclusive, ?string $prepaidAmount, string $payable, bool $paidAt = false): Invoice
    {
        $number = 'RST' . bin2hex(random_bytes(3)) . (++$this->serial);
        $path = $this->dir . '/' . $number . '.xml';
        $prepaidEl = $prepaidAmount !== null ? '<cbc:PrepaidAmount currencyID="RON">' . $prepaidAmount . '</cbc:PrepaidAmount>' : '';
        $this->storage->write($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
         xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
         xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
    <cbc:ID>{$number}</cbc:ID>
    <cbc:IssueDate>2026-05-11</cbc:IssueDate>
    <cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>
    <cbc:DocumentCurrencyCode>RON</cbc:DocumentCurrencyCode>
    <cac:PaymentMeans><cbc:PaymentMeansCode>48</cbc:PaymentMeansCode></cac:PaymentMeans>
    <cac:TaxTotal><cbc:TaxAmount currencyID="RON">210.00</cbc:TaxAmount></cac:TaxTotal>
    <cac:LegalMonetaryTotal>
        <cbc:TaxExclusiveAmount currencyID="RON">1000.00</cbc:TaxExclusiveAmount>
        <cbc:TaxInclusiveAmount currencyID="RON">{$taxInclusive}</cbc:TaxInclusiveAmount>
        {$prepaidEl}
        <cbc:PayableAmount currencyID="RON">{$payable}</cbc:PayableAmount>
    </cac:LegalMonetaryTotal>
</Invoice>
XML);

        $issued = new \DateTimeImmutable('2026-05-11');
        $invoice = (new Invoice())
            ->setCompany($this->company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus(DocumentStatus::SYNCED)
            ->setDirection(InvoiceDirection::INCOMING)
            ->setNumber($number)
            ->setIssueDate($issued)
            ->setDueDate($issued)
            ->setCurrency('RON')
            ->setLanguage('ro')
            ->setSenderName('Furnizor Test SRL')
            ->setReceiverName($this->company->getName())
            ->setAnafMessageId((string) random_int(1000000000, 9999999999))
            ->setXmlPath($path)
            ->setSubtotal('1000.00')
            ->setVatTotal('210.00')
            ->setTotal($storedTotal);
        if ($paidAt) {
            $invoice->setAmountPaid($storedTotal)->setPaidAt($issued);
        }
        $this->em->persist($invoice);

        return $invoice;
    }

    /** @return array<string, list<string>> output rows by invoice number */
    private function rows(string $display): array
    {
        $rows = [];
        foreach (explode("\n", trim($display)) as $line) {
            $cols = explode("\t", $line);
            if (isset($cols[4]) && $cols[0] !== 'action') {
                $rows[$cols[4]] = $cols;
            }
        }

        return $rows;
    }

    private function snapshot(): string
    {
        $c = $this->company->getId()->toRfc4122();

        return json_encode([
            $this->conn->fetchAllAssociative('SELECT id, total, amount_paid, paid_at, payment_method FROM invoice WHERE company_id = ? ORDER BY id', [$c]),
            $this->conn->fetchAllAssociative('SELECT p.id, p.amount FROM payment p JOIN invoice i ON i.id = p.invoice_id WHERE i.company_id = ? ORDER BY p.id', [$c]),
            $this->conn->fetchOne('SELECT COUNT(*) FROM document_event e JOIN invoice i ON i.id = e.invoice_id WHERE i.company_id = ?', [$c]),
        ]);
    }

    private function runCommand(bool $apply): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:efactura:repair-synced-totals'));
        $tester->execute(['--company' => $this->company->getId()->toRfc4122()] + ($apply ? ['--apply' => true] : []), ['capture_stderr_separately' => true]);

        return $tester;
    }
}
