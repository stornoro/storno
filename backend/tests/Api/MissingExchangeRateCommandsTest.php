<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Payment;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationStatus;
use App\Enum\DeclarationType;
use App\Enum\DocumentStatus;
use App\Enum\InvoiceDirection;
use App\Service\ExchangeRateService;
use App\Tests\Support\FakeRates;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:invoice:backfill-exchange-rates and app:declaration:check-rates on a company of their own.
 */
class MissingExchangeRateCommandsTest extends KernelTestCase
{
    private const BNR = [
        '2026-02-27' => ['USD' => '4.0000', 'EUR' => '5.0000'],
        '2026-03-06' => ['USD' => '4.4000', 'EUR' => '5.1000'],
    ];

    private EntityManagerInterface $em;
    private Connection $conn;
    private FilesystemOperator $storage;
    private Company $company;
    private Client $client;
    private string $dir;
    /** @var list<string> */
    private array $csvFiles = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->set(ExchangeRateService::class, FakeRates::of(self::BNR));
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->conn = self::getContainer()->get(Connection::class);
        $this->storage = self::getContainer()->get('default.storage');
        $this->dir = 'test-rates-' . bin2hex(random_bytes(4));

        $template = $this->em->getRepository(Company::class)->findOneBy([]);
        self::assertNotNull($template, 'fixtures must provide a company');
        $this->company = (new Company())->setOrganization($template->getOrganization())->setName('Curs lipsa test ' . bin2hex(random_bytes(3)))
            ->setCif(random_int(10000000, 99999999))->setCity('Bucuresti')->setState('B')->setCountry('RO');
        $this->company->setVatPayer(true);
        $this->client = (new Client())->setCompany($this->company)->setName('Client Exemplu')->setCountry('RO')->setCui('87654321')->setIsVatPayer(true);
        $this->em->persist($this->company);
        $this->em->persist($this->client);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $c = $this->company->getId()->toRfc4122();
        $this->conn->executeStatement('DELETE p FROM payment p JOIN invoice i ON i.id = p.invoice_id WHERE i.company_id = ?', [$c]);
        $this->conn->executeStatement('DELETE l FROM invoice_line l JOIN invoice i ON i.id = l.invoice_id WHERE i.company_id = ?', [$c]);
        $this->conn->executeStatement('UPDATE invoice SET parent_document_id = NULL WHERE company_id = ?', [$c]);
        foreach (['tax_declaration', 'invoice', 'client'] as $table) {
            $this->conn->executeStatement("DELETE FROM $table WHERE company_id = ?", [$c]);
        }
        $this->conn->executeStatement('DELETE FROM company WHERE id = ?', [$c]);
        array_map(static fn (string $f): bool => is_file($f) && unlink($f), $this->csvFiles);
        try {
            $this->storage->deleteDirectory($this->dir);
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testBackfillDryRunApplyAndRevert(): void
    {
        $original = $this->invoice('100.00', date: '2026-03-02');
        $zero = $this->invoice('100.00', rate: '0.0000');
        $storno = $this->invoice('-100.00')->setParentDocument($original);
        $stornoOfStored = $this->invoice('-100.00')->setParentDocument($this->invoice('100.00', rate: '4.2222'));
        $kept = $this->invoice('100.00', rate: '4.3333');
        $draft = $this->invoice('100.00')->setStatus(DocumentStatus::DRAFT);
        $cancelled = $this->invoice('100.00')->setStatus(DocumentStatus::CANCELLED);
        $lei = $this->invoice('100.00', 'RON');
        $unknown = $this->invoice('100.00', 'XXX');
        $received = $this->received('21.00', '105.00'); // the supplier converted at 5.0000
        $receivedAtBnr = $this->received('21.00', '107.10');
        $this->em->flush();
        $before = $this->state();

        $dry = $this->backfill();
        self::assertSame($before, $this->state(), 'a dry run writes nothing');
        self::assertStringContainsString('Would fill 6, no rate available for 1', $dry->getErrorOutput());
        self::assertStringContainsString('dry run, nothing is written: 7 invoices without a rate (5 originals, 2 with a parent document)', $dry->getErrorOutput());
        self::assertStringNotContainsString('--revert', $dry->getErrorOutput());

        $applied = $this->backfill(['--apply' => true]);
        $csv = $this->csvOf($applied);
        $expected = [
            [$original, '4.0000'], [$zero, '4.4000'], [$storno, '4.0000'], [$stornoOfStored, '4.2222'], [$kept, '4.3333'], [$draft, null],
            [$cancelled, null], [$lei, null], [$unknown, null], [$received, '5.0000'], [$receivedAtBnr, '5.1000'],
        ];
        $after = $this->state();
        foreach ($expected as $i => [$invoice, $rate]) {
            self::assertSame($rate, $after[(string) $invoice->getId()]['exchange_rate'], 'invoice ' . $i);
        }
        self::assertSame(array_column($before, 'updated_at'), array_column($after, 'updated_at'));
        self::assertCount(7, file($csv), 'a header and the six changed invoices');
        $c = $this->company->getId()->toRfc4122();
        self::assertStringContainsString("$c\tEUR\t2\t0", $applied->getDisplay());
        self::assertStringContainsString("$c\tXXX\t0\t1", $applied->getDisplay());
        self::assertStringContainsString("USD\t4\t0\t4.0000\t4.4000", $applied->getDisplay());

        self::assertStringContainsString('Filled 0, no rate available for 1', ($again = $this->backfill(['--apply' => true]))->getErrorOutput());
        $this->csvOf($again);

        // Someone corrects one rate by hand: the revert leaves it alone
        $this->conn->executeStatement('UPDATE invoice SET exchange_rate = 4.9999 WHERE id = ?', [(string) $original->getId()]);
        $now = $this->state();
        self::assertStringContainsString('Would revert 5, left alone 1', $this->backfill(['--revert' => $csv])->getErrorOutput());
        self::assertSame($now, $this->state());

        self::assertStringContainsString('Reverted 5, left alone 1', $this->backfill(['--revert' => $csv, '--apply' => true])->getErrorOutput());
        $before[(string) $original->getId()]['exchange_rate'] = '4.9999';
        self::assertSame($before, $this->state(), 'null stays null and 0 stays 0');
    }

    public function testBackfillResumesAfterAPoint(): void
    {
        $first = $this->invoice('100.00');
        $second = $this->invoice('100.00');
        $storno = $this->invoice('-100.00')->setParentDocument($first);
        $this->em->flush();
        $ids = [(string) $first->getId(), (string) $second->getId()];
        sort($ids);

        $this->csvOf($this->backfill(['--apply' => true, '--limit' => '1']));
        self::assertSame([$ids[0]], $this->withRate());

        $resumed = $this->backfill(['--apply' => true, '--after' => 'originals:' . $ids[0]]);
        $this->csvOf($resumed);
        self::assertStringContainsString('2 invoices without a rate', $resumed->getErrorOutput());
        self::assertCount(3, $this->withRate());
        self::assertContains((string) $storno->getId(), $this->withRate());

        self::assertSame(2, $this->backfill(['--after' => 'nonsense'])->getStatusCode());
        self::assertSame(1, $this->backfill(['--revert' => __FILE__])->getStatusCode());
    }

    public function testBackfillStopsOnASignalBeforeTheNextBatch(): void
    {
        $this->invoice('100.00');
        $this->em->flush();
        $command = (new Application(self::$kernel))->find('app:invoice:backfill-exchange-rates');
        $command = $command instanceof \Symfony\Component\Console\Command\LazyCommand ? $command->getCommand() : $command;
        self::assertFalse($command->handleSignal(\SIGINT));
        $tester = new CommandTester($command);
        $tester->execute(['--company' => (string) $this->company->getId(), '--apply' => true], ['capture_stderr_separately' => true]);
        $this->csvOf($tester);

        self::assertSame([], $this->withRate());
    }

    public function testCheckRatesSeparatesTheRateFromOtherChanges(): void
    {
        $this->invoice('1000.00', vat: '210.00');
        $this->em->flush();
        $c = $this->company;
        // What the old code filed for this invoice alone
        $filed = ['R17_1' => '1000', 'R17_2' => '210', 'R27_1' => '0', 'R32_2' => '0', 'R41_2' => '210', 'R42_2' => '0'];
        $storno = $this->declaration(DeclarationType::D300, 3, ['rows' => $filed]);
        $quarterly = $this->declaration(DeclarationType::D300, 1, ['rows' => $filed + ['tip_decont' => 'T']], ['externalXml' => true]);
        $synced = $this->declaration(DeclarationType::D300, 3, null, ['source' => 'anaf_sync'], DeclarationStatus::SUBMITTED);
        $this->declaration(DeclarationType::D300, 2, ['rows' => $filed]);                                      // no such invoice in February
        $this->declaration(DeclarationType::D300, 3, ['rows' => $filed], status: DeclarationStatus::REJECTED); // not filed
        // Added after filing: a difference the rate has nothing to do with
        $this->invoice('500.00', 'RON', vat: '105.00');
        $this->em->flush();
        $before = [$this->state(), $this->conn->fetchAllAssociative('SELECT id, data, status, updated_at FROM tax_declaration WHERE company_id = ? ORDER BY id', [(string) $c->getId()])];

        $tester = $this->check(['--format' => 'json']);
        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        $rows = array_column(json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR), null, 'id');
        self::assertEqualsCanonicalizing([$storno, $quarterly, $synced], array_keys($rows));

        $row = $rows[$storno];
        self::assertSame(['storno', 'data', 1, ['USD' => 1], 'rate', '2026-03'], [$row['origin'], $row['filedSource'], $row['affectedInvoices'], $row['currencies'], $row['result'], $row['period']]);
        self::assertSame(
            ['filed' => '1000', 'recomputed' => '4900', 'recomputedOneToOne' => '1500', 'difference' => '3900', 'rateEffect' => '3400', 'other' => '500'],
            $row['figures']['collected_base'],
        );
        self::assertSame(['714', '105'], [$row['figures']['net_vat']['rateEffect'], $row['figures']['net_vat']['other']]);
        self::assertSame(['uploaded', '2026-Q1', 'other-origin'], [$rows[$quarterly]['origin'], $rows[$quarterly]['period'], $rows[$quarterly]['result']]);
        self::assertSame(['synced', 'no-figures', null], [$rows[$synced]['origin'], $rows[$synced]['result'], $rows[$synced]['figures']['net_vat']['filed']]);

        self::assertSame($before, [$this->state(), $this->conn->fetchAllAssociative('SELECT id, data, status, updated_at FROM tax_declaration WHERE company_id = ? ORDER BY id', [(string) $c->getId()])]);

        $text = $this->check(['--limit' => '1']);
        self::assertStringContainsString("\tcollected_base\t", $text->getDisplay());
        self::assertStringContainsString('1 returns with such invoices', $text->getErrorOutput());
        self::assertCount(0, json_decode($this->check(['--type' => 'd394', '--format' => 'json'])->getDisplay(), true));
        self::assertSame(2, $this->check(['--type' => 'd112'])->getStatusCode());
    }

    public function testCheckRatesReadsAnUploadedD394AndCountsInvoicesPaidInTheMonthOfAD406(): void
    {
        $path = $this->dir . '/d394.xml';
        $this->storage->write($path, '<declaratie394 xmlns="mfp:anaf:dgti:d394:declaratie:v5" luna="3" an="2026"><op1 tip="L" baza="900" tva="189"/><op1 tip="A" baza="50" tva="11"/></declaratie394>');
        $uploaded = $this->declaration(DeclarationType::D394, 3, ['rows' => ['tip_D394' => 'L'], 'uploadedXml' => true], ['externalXml' => true], xmlPath: $path);
        $saft = $this->declaration(DeclarationType::D406, 4, null);
        $invoice = $this->invoice('100.00', vat: '21.00');
        $invoice->addPayment((new Payment())->setCompany($this->company)->setAmount('121.00')->setCurrency('USD')->setPaymentDate(new \DateTime('2026-04-10'))->setPaymentMethod('bank_transfer'));
        $this->em->flush();

        $rows = array_column(json_decode($this->check(['--format' => 'json'])->getDisplay(), true), null, 'id');
        self::assertSame(['xml', '900', '189'], [$rows[$uploaded]['filedSource'], $rows[$uploaded]['figures']['sales_base']['filed'], $rows[$uploaded]['figures']['sales_vat']['filed']]);
        self::assertSame(['USD' => 1], $rows[$saft]['currencies']);
    }

    public function testCheckRatesReportsAReturnThatCannotBeRecomputed(): void
    {
        $this->invoice('100.00', 'XXX');
        $id = $this->declaration(DeclarationType::D300, 3, ['rows' => ['R17_1' => '100', 'R17_2' => '0']]);
        $this->em->flush();

        $tester = $this->check(['--format' => 'json']);
        $row = json_decode($tester->getDisplay(), true)[0];
        self::assertSame([$id, 'failed'], [$row['id'], $row['result']]);
        self::assertStringContainsString('1 factura in XXX', $row['notes'][0]);
        self::assertSame(1, $tester->getStatusCode());
    }

    private function invoice(string $net, string $currency = 'USD', ?string $rate = null, string $date = '2026-03-09', string $vat = '0.00'): Invoice
    {
        $line = (new InvoiceLine())->setDescription('Linie')->setQuantity('1.00')->setUnitOfMeasure('buc')->setUnitPrice($net)->setLineTotal($net)
            ->setVatRate($vat === '0.00' ? '0.00' : '21.00')->setVatAmount($vat)->setVatCategoryCode($vat === '0.00' ? 'E' : 'S');
        $invoice = (new Invoice())->setCompany($this->company)->setClient($this->client)->setDirection(InvoiceDirection::OUTGOING)->setStatus(DocumentStatus::ISSUED)
            ->setNumber('CL' . bin2hex(random_bytes(5)))->setIssueDate(new \DateTime($date))->setDueDate(new \DateTime($date))->setCurrency($currency)->setExchangeRate($rate)
            ->setSubtotal($net)->setVatTotal($vat)->setTotal(bcadd($net, $vat, 2))->addLine($line);
        $this->em->persist($invoice);

        return $invoice;
    }

    private function received(string $vat, string $vatInLei): Invoice
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.xml';
        $this->storage->write($path, '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">'
            . '<cbc:ID>F-1</cbc:ID><cbc:IssueDate>2026-03-09</cbc:IssueDate><cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>'
            . '<cac:TaxTotal><cbc:TaxAmount currencyID="EUR">' . $vat . '</cbc:TaxAmount></cac:TaxTotal>'
            . '<cac:TaxTotal><cbc:TaxAmount currencyID="RON">' . $vatInLei . '</cbc:TaxAmount></cac:TaxTotal></Invoice>');

        return $this->invoice('100.00', 'EUR', vat: $vat)->setClient(null)->setDirection(InvoiceDirection::INCOMING)->setStatus(DocumentStatus::SYNCED)->setXmlPath($path);
    }

    private function declaration(DeclarationType $type, int $month, ?array $data, array $metadata = [], DeclarationStatus $status = DeclarationStatus::ACCEPTED, ?string $xmlPath = null): string
    {
        $declaration = (new TaxDeclaration())->setCompany($this->company)->setType($type)->setYear(2026)->setMonth($month)->setPeriodType('monthly')
            ->setStatus($status)->setMetadata($metadata)->setXmlPath($xmlPath);
        $declaration->setData($data);
        $this->em->persist($declaration);

        return (string) $declaration->getId();
    }

    /** @return array<string, array<string, mixed>> */
    private function state(): array
    {
        return $this->conn->fetchAllAssociativeIndexed('SELECT id, exchange_rate, updated_at, status, total FROM invoice WHERE company_id = ? ORDER BY id', [(string) $this->company->getId()]);
    }

    /** @return list<string> */
    private function withRate(): array
    {
        return $this->conn->fetchFirstColumn('SELECT id FROM invoice WHERE company_id = ? AND exchange_rate > 0 ORDER BY id', [(string) $this->company->getId()]);
    }

    private function backfill(array $options = []): CommandTester
    {
        return $this->runTester('app:invoice:backfill-exchange-rates', $options);
    }

    private function check(array $options = []): CommandTester
    {
        return $this->runTester('app:declaration:check-rates', $options);
    }

    private function runTester(string $command, array $options): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($options + ['--company' => (string) $this->company->getId()], ['capture_stderr_separately' => true]);

        return $tester;
    }

    private function csvOf(CommandTester $tester): string
    {
        self::assertSame(1, preg_match('/--revert=(\S+\.csv)/', $tester->getErrorOutput(), $m), $tester->getErrorOutput());

        return $this->csvFiles[] = $m[1];
    }
}
