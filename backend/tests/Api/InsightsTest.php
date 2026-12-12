<?php

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Supplier;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The insights of a client, a supplier, an invoice, the month's purchases and the month against
 * normal, read from the monthly summary tables that follow every invoice write.
 */
class InsightsTest extends ApiTestCase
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

    private function supplier(): Supplier
    {
        $cif = (string) random_int(10000000, 99999999);
        $supplier = (new Supplier())->setCompany($this->company())->setName('Furnizor Test ' . $cif . ' SRL')->setCif($cif);
        $this->em()->persist($supplier);
        $this->em()->flush();

        return $supplier;
    }

    private function client(): Client
    {
        $cui = (string) random_int(10000000, 99999999);
        $client = (new Client())->setCompany($this->company())->setType('company')->setName('Client Test ' . $cui . ' SRL')->setCui($cui)->setCountry('RO');
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $lines description, quantity, unit price
     */
    private function invoice(Supplier|Client $party, \DateTimeImmutable $issueDate, array $lines, ?int $paidDaysAfterDue = null, int $termDays = 10): Invoice
    {
        $incoming = $party instanceof Supplier;
        $company = $this->company();
        $party = $this->em()->find($party::class, $party->getId());
        $invoice = (new Invoice())
            ->setCompany($company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus($incoming ? DocumentStatus::SYNCED : DocumentStatus::ISSUED)
            ->setDirection($incoming ? InvoiceDirection::INCOMING : InvoiceDirection::OUTGOING)
            ->setNumber('INS' . substr(md5(uniqid('', true)), 0, 8) . (++$this->serial))
            ->setIssueDate($issueDate)
            ->setDueDate($issueDate->modify("+$termDays days"))
            ->setCurrency('RON')
            ->setLanguage('ro');
        if ($incoming) {
            $invoice->setSupplier($party)->setSenderCif($party->getCif())->setSenderName($party->getName())->setReceiverName($company->getName());
        } else {
            $invoice->setClient($party)->setReceiverCif($party->getCui())->setReceiverName($party->getName())->setSenderName($company->getName());
        }

        $net = '0.00';
        foreach ($lines as $position => [$description, $quantity, $unitPrice]) {
            $lineTotal = bcmul($quantity, $unitPrice, 2);
            $line = (new InvoiceLine())
                ->setPosition($position + 1)
                ->setDescription($description)
                ->setQuantity($quantity)
                ->setUnitOfMeasure('buc')
                ->setUnitPrice($unitPrice)
                ->setVatRate('21.00')
                ->setVatAmount(bcmul($lineTotal, '0.21', 2))
                ->setLineTotal($lineTotal);
            $invoice->addLine($line);
            $net = bcadd($net, $lineTotal, 2);
        }
        $vat = bcmul($net, '0.21', 2);
        $invoice->setSubtotal($net)->setVatTotal($vat)->setTotal(bcadd($net, $vat, 2));
        if ($paidDaysAfterDue !== null) {
            $invoice->setAmountPaid($invoice->getTotal())->setPaidAt($issueDate->modify('+' . ($termDays + $paidDaysAfterDue) . ' days')->setTime(12, 0));
        }

        $this->em()->persist($invoice);
        $this->em()->flush();

        return $invoice;
    }

    private function period(\DateTimeImmutable $month): string
    {
        return $month->format('d/m/Y') . ' ' . $month->modify('last day of this month')->format('d/m/Y');
    }

    public function testSupplierGroupsTheSameServiceBilledUnderMonthlyNames(): void
    {
        $supplier = $this->supplier();
        // Four months of the same service, each named after its period; month 3 was never billed
        // and the price rises in the last one.
        foreach ([5 => '100.00', 4 => '100.00', 2 => '100.00', 1 => '125.00'] as $monthsAgo => $price) {
            $month = $this->monthStart($monthsAgo);
            $this->invoice($supplier, $month->modify('+2 days'), [
                ['SERVICII ADMINISTRARE  CLADIRE  - (ABC) lt;br gt;' . $this->period($month), '10', $price],
                ['Transport', '1', '50.00'],
            ]);
        }

        $data = $this->apiGet('/api/v1/suppliers/' . $supplier->getId()->toRfc4122() . '/insights', $this->headers());
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame('4450.00', $data['purchases']['net']);
        $this->assertSame(4, $data['purchases']['invoiceCount']);
        $this->assertCount(12, $data['monthly']);
        $this->assertSame('1300.00', $data['monthly'][10]['net']);
        $this->assertSame('0.00', $data['monthly'][11]['net']);

        $this->assertCount(2, $data['topItems'], 'four monthly names are one item, plus Transport');
        $service = $data['topItems'][0];
        $this->assertSame('SERVICII ADMINISTRARE CLADIRE - (ABC)', $service['name']);
        $this->assertSame('4250.00', $service['net']);
        $this->assertSame(4, $service['invoiceCount']);
        $this->assertTrue($service['grouped']);
        $this->assertStringContainsString('lt;br gt;', $service['samples'][0], 'the description as received is kept');
        $this->assertFalse($data['topItems'][1]['grouped']);

        $this->assertSame($service['hash'], $data['priceWatch']['hash']);
        $this->assertSame('125.00', $data['priceWatch']['unitPrice']);
        $this->assertSame('100.00', $data['priceWatch']['previousPrice']);
        $this->assertSame(25.0, (float) $data['priceWatch']['changePercent']);
        $this->assertSame('250.00', $data['priceWatch']['impact']);
        $this->assertCount(4, $data['priceWatch']['history']);

        // Price trend over the window: the service rose 25%, Transport stayed at 50.
        $prices = $data['prices'];
        $this->assertSame(['up' => 1, 'down' => 0, 'stable' => 1], ['up' => $prices['up'], 'down' => $prices['down'], 'stable' => $prices['stable']]);
        $this->assertSame([$service['hash'], $data['topItems'][1]['hash']], array_column($prices['items'], 'hash'), 'items keep the order of what was spent on them');
        $this->assertSame('100.00', $prices['items'][0]['firstPrice']);
        $this->assertSame('125.00', $prices['items'][0]['lastPrice']);
        $this->assertSame(25.0, (float) $prices['items'][0]['changePercent']);
        $this->assertSame('up', $prices['items'][0]['direction']);
        $this->assertCount(4, $prices['items'][0]['history']);
        $this->assertSame('stable', $prices['items'][1]['direction']);
        $this->assertSame(23.9, (float) $prices['avgChangePercent'], 'weighted by what was spent: 25% on 4250, 0% on 200');

        $this->assertSame($service['hash'], $data['periods']['hash']);
        $this->assertSame([$this->monthStart(3)->format('Y-m')], $data['periods']['missing']);
        $this->assertSame([], $data['periods']['repeated']);
        $this->assertCount(5, $data['periods']['months']);

        $this->assertSame(4, $data['payable']['openCount']);
        $this->assertSame('5384.50', $data['payable']['totals'][0]['total']);
    }

    public function testClientPaymentBehaviourSalesAndItems(): void
    {
        $client = $this->client();
        // Six invoices paid 10 days after the due date, one still open.
        for ($monthsAgo = 7; $monthsAgo >= 2; $monthsAgo--) {
            $this->invoice($client, $this->monthStart($monthsAgo)->modify('+1 day'), [['Abonament lunar ' . $this->monthStart($monthsAgo)->format('m/Y'), '1', '1000.00']], 10);
        }
        $open = $this->invoice($client, $this->monthStart(1)->modify('+1 day'), [['Abonament lunar ' . $this->monthStart(1)->format('m/Y'), '1', '1300.00']]);

        $data = $this->apiGet('/api/v1/clients/' . $client->getId()->toRfc4122() . '/insights', $this->headers());
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame(10.0, (float) $data['payment']['avgDaysLate']);
        $this->assertSame(6, $data['payment']['paidCount']);
        $this->assertNull($data['payment']['previousAvgDaysLate']);
        $this->assertCount(6, $data['payment']['points']);
        $this->assertSame(10, $data['payment']['points'][0]['daysLate']);

        $this->assertSame('7300.00', $data['sales']['net']);
        $this->assertSame(7, $data['sales']['invoiceCount']);
        $this->assertGreaterThan(0, $data['sales']['share']);
        $this->assertSame($this->monthStart(1)->modify('+1 day')->format('Y-m-d'), $data['sales']['lastInvoiceDate']);

        $this->assertCount(1, $data['topItems']);
        $this->assertSame('Abonament lunar', $data['topItems'][0]['name']);
        $this->assertSame(100.0, (float) $data['topItems'][0]['share']);

        $context = $this->apiGet('/api/v1/invoices/' . $open->getId()->toRfc4122() . '/insights', $this->headers());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('outgoing', $context['direction']);
        $this->assertSame($open->getDueDate()->modify('+10 days')->format('Y-m-d'), $context['expectedPayment']['date']);
        $this->assertSame(6, $context['expectedPayment']['basedOn']);
        $this->assertSame('1000.00', $context['usual']['median']);
        $this->assertSame(30.0, (float) $context['usual']['differencePercent']);
        $this->assertCount(7, $context['usual']['history']);
        $this->assertTrue($context['usual']['history'][6]['current']);
        $this->assertSame('1573.00', $context['exposure']['balance']);
    }

    public function testReceivedInvoiceShowsPriceChangeCleanLinesAndTheWeek(): void
    {
        $supplier = $this->supplier();
        foreach ([3, 2] as $monthsAgo) {
            $month = $this->monthStart($monthsAgo);
            $this->invoice($supplier, $month->modify('+3 days'), [['Transport marfa ' . $this->period($month), '100', '32.00']]);
        }
        $month = $this->monthStart(1);
        $current = $this->invoice($supplier, $month->modify('+3 days'), [
            ['Transport marfa ' . $this->period($month), '100', '40.00'],
            ['Ambalaje', '10', '10.00'],
        ]);

        $data = $this->apiGet('/api/v1/invoices/' . $current->getId()->toRfc4122() . '/insights', $this->headers());
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame('incoming', $data['direction']);
        $this->assertCount(1, $data['priceChanges']);
        $change = $data['priceChanges'][0];
        $this->assertSame('Transport marfa', $change['name']);
        $this->assertSame('40.00', $change['unitPrice']);
        $this->assertSame('32.00', $change['previousPrice']);
        $this->assertSame(25.0, (float) $change['changePercent']);
        $this->assertSame('800.00', $change['impact']);
        $this->assertCount(3, $change['history']);

        $this->assertSame('Transport marfa', $data['lines'][0]['name']);
        $this->assertSame($month->format('Y-m-d'), $data['lines'][0]['period']['from']);
        $this->assertNull($data['lines'][1]['period']);
        $this->assertSame(97.6, (float) $data['lines'][0]['share']);

        $this->assertSame($current->getTotal(), $data['dueWeek']['current']);
        $this->assertCount(7, $data['dueWeek']['days']);
        $this->assertNull($data['usual']['differencePercent'], 'two earlier invoices are too few for a usual value');
    }

    public function testSummariesFollowAnInvoiceThatMovesOrIsCancelled(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, $this->monthStart(2)->modify('+4 days'), [['Servicii consultanta', '2', '500.00']]);
        $url = '/api/v1/clients/' . $client->getId()->toRfc4122() . '/insights';

        $this->assertSame('1000.00', $this->apiGet($url, $this->headers())['monthly'][9]['net']);

        $invoice = $this->em()->find(Invoice::class, $invoice->getId());
        $invoice->setIssueDate($this->monthStart(1)->modify('+4 days'));
        $this->em()->flush();
        $moved = $this->apiGet($url, $this->headers());
        $this->assertSame('0.00', $moved['monthly'][9]['net']);
        $this->assertSame('1000.00', $moved['monthly'][10]['net']);

        $invoice = $this->em()->find(Invoice::class, $invoice->getId());
        $invoice->setStatus(DocumentStatus::CANCELLED);
        $this->em()->flush();
        $cancelled = $this->apiGet($url, $this->headers());
        $this->assertSame('0.00', $cancelled['sales']['net']);
        $this->assertSame([], $cancelled['topItems']);
    }

    public function testExpensesReportForOneMonth(): void
    {
        // A month far in the past that no other test or earlier run has put purchases in.
        $month = null;
        for ($attempt = 0; $attempt < 40 && $month === null; $attempt++) {
            $candidate = new \DateTimeImmutable(sprintf('%d-%02d-01', random_int(2000, 2015), random_int(1, 12)));
            $existing = $this->apiGet('/api/v1/reports/expenses?month=' . $candidate->format('Y-m'), $this->headers())['total'];
            if ((float) $existing['net'] === 0.0 && (float) $existing['previousMonthNet'] === 0.0) {
                $month = $candidate;
            }
        }
        $this->assertNotNull($month, 'no empty month found for the test');
        $big = $this->supplier();
        $small = $this->supplier();
        $previous = $month->modify('-1 month');

        $this->invoice($big, $previous->modify('+5 days'), [['Materiale consumabile', '100', '20.00']]);
        $this->invoice($big, $month->modify('+5 days'), [['Materiale consumabile', '100', '30.00']]);
        $this->invoice($small, $previous->modify('+6 days'), [['Chirie ' . $this->period($previous), '1', '1000.00']]);
        $this->invoice($small, $month->modify('+6 days'), [['Chirie ' . $this->period($month), '1', '1000.00']]);

        $data = $this->apiGet('/api/v1/reports/expenses?month=' . $month->format('Y-m'), $this->headers());
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame('4000.00', $data['total']['net']);
        $this->assertSame('3000.00', $data['total']['previousMonthNet']);
        $this->assertSame(33.3, (float) $data['total']['changePercent']);
        if ($data['total']['lastYearNet'] === null) {
            $this->assertNull($data['total']['yoyPercent'], 'no base, no percent');
        }
        $this->assertSame('4000.00', $data['monthly'][11]['net']);

        $this->assertSame($big->getId()->toRfc4122(), $data['topSuppliers'][0]['id']);
        $this->assertSame('3000.00', $data['topSuppliers'][0]['net']);
        $this->assertSame(50.0, (float) $data['topSuppliers'][0]['changePercent']);
        $this->assertSame(100.0, (float) $data['topSuppliers'][0]['growthContribution']);
        $this->assertSame(0.0, (float) $data['topSuppliers'][1]['changePercent']);

        $this->assertSame(['Materiale consumabile', 'Chirie'], array_column($data['topItems'], 'name'));
        $kinds = array_column($data['signals'], 'kind');
        $this->assertContains('total', $kinds);
        $this->assertContains('price', $kinds);

        $this->apiGet('/api/v1/reports/expenses?month=2026-13', $this->headers());
        $this->assertResponseStatusCodeSame(422);
    }

    /** A month far in the past with no summary rows of that type in it or in the twelve months before. */
    private function emptyVsNormalMonth(string $type): \DateTimeImmutable
    {
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $candidate = new \DateTimeImmutable(sprintf('%d-%02d-01', random_int(1950, 1985), random_int(1, 12)));
            $existing = $this->apiGet('/api/v1/reports/vs-normal?type=' . $type . '&month=' . $candidate->format('Y-m'), $this->headers());
            if ($existing['parties'] === [] && $existing['missing'] === [] && $existing['total']['normal'] === null) {
                return $candidate;
            }
        }
        $this->fail('no empty month found for the test');
    }

    public function testMonthAgainstNormalForSuppliers(): void
    {
        $month = $this->emptyVsNormalMonth('supplier');
        $regular = $this->supplier();
        $new = $this->supplier();
        $gone = $this->supplier();
        $ago = static fn (int $months): \DateTimeImmutable => $month->modify("-$months months")->modify('+4 days');

        // Three earlier months of 1000, 2000 and 3000, so the normal month is 2000.
        foreach ([3 => '1000.00', 2 => '2000.00', 1 => '3000.00', 0 => '3000.00'] as $monthsAgo => $net) {
            $this->invoice($regular, $ago($monthsAgo), [['Servicii mentenanta', '1', $net]]);
        }
        $this->invoice($new, $ago(0), [['Echipamente', '1', '1000.00']]);
        // Seen in three months with a gap, then nothing in the month asked for.
        foreach ([5, 4, 1] as $monthsAgo) {
            $this->invoice($gone, $ago($monthsAgo), [['Chirie depozit', '1', '500.00']]);
        }

        $data = $this->apiGet('/api/v1/reports/vs-normal?month=' . $month->format('Y-m'), $this->headers());
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame('supplier', $data['type'], 'supplier is the default type');
        $this->assertSame($month->format('Y-m'), $data['month']);
        $this->assertSame(12, $data['windowMonths']);
        $this->assertNotNull($data['updatedAt']);

        // Five earlier months have purchases: 500, 500, 1000, 2000 and 3500.
        $this->assertSame('4000.00', $data['total']['net']);
        $this->assertSame('1500.00', $data['total']['normal']);
        $this->assertSame(166.7, (float) $data['total']['changePercent']);
        $this->assertSame(2, $data['total']['partyCount']);

        $this->assertCount(2, $data['parties']);
        $first = $data['parties'][0];
        $this->assertSame($regular->getId()->toRfc4122(), $first['id']);
        $this->assertSame($regular->getName(), $first['name']);
        $this->assertSame('3000.00', $first['net']);
        $this->assertSame(1, $first['invoiceCount']);
        $this->assertSame('2000.00', $first['normal']);
        $this->assertSame(3, $first['monthsSeen']);
        $this->assertSame('1000.00', $first['difference']);
        $this->assertSame(50.0, (float) $first['changePercent']);
        $this->assertSame(75.0, (float) $first['share']);
        $this->assertFalse($first['isNew']);

        $second = $data['parties'][1];
        $this->assertSame($new->getId()->toRfc4122(), $second['id']);
        $this->assertNull($second['normal']);
        $this->assertNull($second['difference']);
        $this->assertNull($second['changePercent']);
        $this->assertSame(0, $second['monthsSeen']);
        $this->assertTrue($second['isNew']);

        $this->assertSame('0.00', $data['othersNet']);
        $this->assertSame([[
            'id' => $gone->getId()->toRfc4122(),
            'name' => $gone->getName(),
            'normal' => '500.00',
            'monthsSeen' => 3,
        ]], $data['missing']);
    }

    public function testMonthAgainstNormalForClientsAndBadParameters(): void
    {
        $month = $this->emptyVsNormalMonth('client');
        $client = $this->client();
        $this->invoice($client, $month->modify('-6 months')->modify('+2 days'), [['Abonament', '1', '800.00']]);
        $this->invoice($client, $month->modify('+2 days'), [['Abonament', '1', '600.00']]);

        $data = $this->apiGet('/api/v1/reports/vs-normal?type=client&month=' . $month->format('Y-m'), $this->headers());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('client', $data['type']);
        $this->assertCount(1, $data['parties']);
        $this->assertSame($client->getId()->toRfc4122(), $data['parties'][0]['id']);
        $this->assertSame('800.00', $data['parties'][0]['normal'], 'the five months without invoices do not lower the average');
        $this->assertSame(1, $data['parties'][0]['monthsSeen']);
        $this->assertSame('-200.00', $data['parties'][0]['difference']);
        $this->assertSame(-25.0, (float) $data['parties'][0]['changePercent']);
        $this->assertSame(100.0, (float) $data['parties'][0]['share']);
        $this->assertSame([], $data['missing']);

        $error = $this->apiGet('/api/v1/reports/vs-normal?type=product', $this->headers());
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('INVALID_TYPE', $error['code']);
        $error = $this->apiGet('/api/v1/reports/vs-normal?month=2026-13', $this->headers());
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('INVALID_MONTH', $error['code']);
    }

    public function testInsightsOfAnotherOrganizationAreNotFound(): void
    {
        $this->apiGet('/api/v1/clients/' . Uuid::v7()->toRfc4122() . '/insights', $this->headers());
        $this->assertResponseStatusCodeSame(404);
        $this->apiGet('/api/v1/suppliers/not-a-uuid/insights', $this->headers());
        $this->assertResponseStatusCodeSame(404);
    }
}
