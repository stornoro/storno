<?php

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\RecurringInvoice;
use App\Entity\Supplier;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The client and supplier lists with withSummary=1: the figures on top, the chip counts, the
 * figures of each row and the filters and sort behind the chips.
 */
class PartyListSummaryTest extends ApiTestCase
{
    private string $companyId;
    private int $serial = 0;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
        // Every partner of a test carries this word, so a search narrows the list to them.
        $this->tag = 'Plsum' . substr(md5(uniqid('', true)), 0, 8);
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

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }

    private function supplier(string $name): Supplier
    {
        $cif = (string) random_int(10000000, 99999999);
        $supplier = (new Supplier())->setCompany($this->company())->setName("$this->tag $name SRL")->setCif($cif);
        $this->em()->persist($supplier);
        $this->em()->flush();

        return $supplier;
    }

    private function client(string $name): Client
    {
        $cui = (string) random_int(10000000, 99999999);
        $client = (new Client())->setCompany($this->company())->setType('company')->setName("$this->tag $name SRL")->setCui($cui)->setCountry('RO');
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    /**
     * One invoice of $net plus 21% VAT. $dueInDays is counted from today; $paidDaysAfterDue marks it
     * fully paid that many days after its due date.
     */
    private function invoice(Supplier|Client $party, \DateTimeImmutable $issueDate, string $net, int $dueInDays, ?int $paidDaysAfterDue = null, string $currency = 'RON', ?DocumentStatus $status = null, string $amountPaid = '0.00'): Invoice
    {
        $incoming = $party instanceof Supplier;
        $company = $this->company();
        $party = $this->em()->find($party::class, $party->getId());
        $due = $this->today()->modify(sprintf('%+d days', $dueInDays));
        $vat = bcmul($net, '0.21', 2);
        $invoice = (new Invoice())
            ->setCompany($company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus($status ?? ($incoming ? DocumentStatus::SYNCED : DocumentStatus::ISSUED))
            ->setDirection($incoming ? InvoiceDirection::INCOMING : InvoiceDirection::OUTGOING)
            ->setNumber('PLS' . substr(md5(uniqid('', true)), 0, 8) . (++$this->serial))
            ->setIssueDate($issueDate)
            ->setDueDate($due)
            ->setCurrency($currency)
            ->setExchangeRate($currency === 'RON' ? null : '5.0000')
            ->setLanguage('ro')
            ->setSubtotal($net)
            ->setVatTotal($vat)
            ->setTotal(bcadd($net, $vat, 2))
            ->setAmountPaid($amountPaid);
        if ($incoming) {
            $invoice->setSupplier($party)->setSenderCif($party->getCif())->setSenderName($party->getName())->setReceiverName($company->getName());
        } else {
            $invoice->setClient($party)->setReceiverCif($party->getCui())->setReceiverName($party->getName())->setSenderName($company->getName());
        }
        if ($paidDaysAfterDue !== null) {
            $invoice->setAmountPaid($invoice->getTotal())->setPaidAt($due->modify(sprintf('%+d days', $paidDaysAfterDue))->setTime(12, 0));
        }

        $this->em()->persist($invoice);
        $this->em()->flush();

        return $invoice;
    }

    /** @return array<string, mixed> */
    private function list(string $path, array $query = []): array
    {
        $query += ['search' => $this->tag, 'withSummary' => 1, 'limit' => 50];

        return $this->apiGet($path . '?' . http_build_query($query), $this->headers());
    }

    /** @return list<string> names on the page, in order, without the test tag */
    private function names(array $data): array
    {
        return array_map(fn (array $row): string => trim(str_replace([$this->tag, ' SRL'], '', $row['name'])), $data['data']);
    }

    public function testSupplierRowsCountOnlyEligibleInvoicesPerCurrency(): void
    {
        $enel = $this->supplier('Enel');
        $orange = $this->supplier('Orange');
        $idle = $this->supplier('Idle');
        $lastMonth = $this->today()->modify('first day of last month')->modify('+4 days');

        // Enel: one open RON invoice due later, one open EUR invoice overdue, one paid.
        $this->invoice($enel, $lastMonth, '1000.00', 10);
        $this->invoice($enel, $lastMonth->modify('+1 day'), '100.00', -20, currency: 'EUR');
        $this->invoice($enel, $lastMonth->modify('+2 days'), '500.00', -5, paidDaysAfterDue: 0);
        // Not counted anywhere: a draft and a cancelled invoice.
        $this->invoice($enel, $this->today(), '9999.00', -30, status: DocumentStatus::DRAFT);
        $this->invoice($enel, $this->today(), '9999.00', -30, status: DocumentStatus::CANCELLED);
        // Orange: half paid, overdue.
        $this->invoice($orange, $lastMonth, '200.00', -3, amountPaid: '121.00');
        // Idle: one invoice older than the window, fully paid.
        $this->invoice($idle, $this->today()->modify('-14 months'), '50.00', -400, paidDaysAfterDue: 1);

        $data = $this->list('/api/v1/suppliers');
        $this->assertResponseIsSuccessful();
        $rows = $data['rows'];
        $enelId = $enel->getId()->toRfc4122();
        $enelRow = $rows[$enelId];

        // 1000 + 500 RON and 100 EUR at the invoice rate of 5.
        $this->assertSame('2000.00', $enelRow['net']);
        $this->assertSame(3, $enelRow['invoiceCount']);
        $this->assertSame($lastMonth->modify('+2 days')->format('Y-m-d'), $enelRow['lastInvoiceDate']);
        $byCurrency = array_column($enelRow['open'], null, 'currency');
        $this->assertSame(['RON', 'EUR'], array_keys($byCurrency), 'Currencies are never added together');
        $this->assertSame('1210.00', $byCurrency['RON']['total']);
        $this->assertSame('0.00', $byCurrency['RON']['overdue']);
        $this->assertSame(1, $byCurrency['RON']['openCount']);
        $this->assertSame($this->today()->modify('+10 days')->format('Y-m-d'), $byCurrency['RON']['nextDueDate']);
        $this->assertSame('121.00', $byCurrency['EUR']['overdue']);
        $this->assertSame($this->today()->modify('-20 days')->format('Y-m-d'), $byCurrency['EUR']['oldestOverdueDate']);

        $orangeRow = $rows[$orange->getId()->toRfc4122()];
        $this->assertSame('121.00', $orangeRow['open'][0]['total']);
        $this->assertSame('121.00', $orangeRow['open'][0]['overdue']);

        $idleRow = $rows[$idle->getId()->toRfc4122()];
        $this->assertSame('0.00', $idleRow['net']);
        $this->assertSame([], $idleRow['open']);
        $this->assertNotNull($idleRow['lastInvoiceDate']);

        // The lifetime fields keep their older rule (every invoice not deleted), which API clients read.
        $legacy = array_column($data['data'], null, 'id')[$enelId];
        $this->assertSame(5, $legacy['invoiceCount']);
        $this->assertArrayHasKey('invoiceTotal', $legacy);
        $this->assertArrayHasKey('phone', $legacy);
        $this->assertArrayHasKey('county', $legacy);

        // Default open balance sort puts the largest balance first: Enel (1210 RON + 605 EUR) before Orange.
        $sorted = $this->list('/api/v1/suppliers', ['sort' => 'openBalance']);
        $this->assertSame(['Enel', 'Orange', 'Idle'], $this->names($sorted));

        $this->assertSame(['Enel', 'Orange'], $this->names($this->list('/api/v1/suppliers', ['hasOpenBalance' => 1, 'sort' => 'name'])));
        $this->assertSame(['Enel', 'Orange'], $this->names($this->list('/api/v1/suppliers', ['hasOverdue' => 1, 'sort' => 'name'])));
        $this->assertSame(['Idle'], $this->names($this->list('/api/v1/suppliers', ['noRecentInvoices' => 1])));
    }

    public function testSupplierSummaryAndCountsMoveWithANewInvoice(): void
    {
        $before = $this->list('/api/v1/suppliers');
        $this->assertSame(['all', 'unpaid', 'overdue', 'inactive', 'nonVatPayer', 'noRecentInvoices'], array_keys($before['counts']));
        $this->assertArrayHasKey('net', $before['summary']);

        $supplier = $this->supplier('Dedeman');
        $this->invoice($supplier, $this->today()->modify('-40 days'), '1000.00', -10);
        $inactive = $this->supplier('Inactive');
        $inactiveEntity = $this->em()->find(Supplier::class, $inactive->getId());
        $inactiveEntity->setInactive(true);
        $this->em()->flush();

        $after = $this->list('/api/v1/suppliers');
        $this->assertSame($before['counts']['all'] + 2, $after['counts']['all']);
        $this->assertSame($before['counts']['unpaid'] + 1, $after['counts']['unpaid']);
        $this->assertSame($before['counts']['overdue'] + 1, $after['counts']['overdue']);
        $this->assertSame($before['counts']['inactive'] + 1, $after['counts']['inactive']);
        $this->assertSame($before['counts']['noRecentInvoices'] + 1, $after['counts']['noRecentInvoices']);
        $this->assertSame($before['summary']['openPartners'] + 1, $after['summary']['openPartners']);
        $this->assertSame($before['summary']['overduePartners'] + 1, $after['summary']['overduePartners']);

        $ron = static fn (array $s, string $key): float => (float) (array_column($s['open'], null, 'currency')['RON'][$key] ?? 0);
        $this->assertEqualsWithDelta($ron($before['summary'], 'total') + 1210, $ron($after['summary'], 'total'), 0.001);
        $this->assertEqualsWithDelta($ron($before['summary'], 'overdue') + 1210, $ron($after['summary'], 'overdue'), 0.001);
        $this->assertEqualsWithDelta((float) $before['summary']['net'] + 1000, (float) $after['summary']['net'], 0.001);

        $this->assertSame(['Inactive'], $this->names($this->list('/api/v1/suppliers', ['anafInactive' => 1])));
    }

    public function testClientPaymentDelayRecurringAndReminders(): void
    {
        $alfa = $this->client('Alfa');
        $brio = $this->client('Brio');
        $issued = $this->today()->modify('first day of this month')->modify('-3 months');

        // Alfa: five invoices paid 12 days late and one still open. Brio: four paid on time.
        for ($i = 0; $i < 5; $i++) {
            $this->invoice($alfa, $issued->modify("+$i days"), '100.00', -60, paidDaysAfterDue: 12);
        }
        $this->invoice($alfa, $issued->modify('+10 days'), '100.00', -15);
        for ($i = 0; $i < 4; $i++) {
            $this->invoice($brio, $issued->modify("+$i days"), '100.00', -60, paidDaysAfterDue: 0);
        }

        $recurring = (new RecurringInvoice())
            ->setCompany($this->company())
            ->setClient($this->em()->find(Client::class, $brio->getId()))
            ->setNextIssuanceDate(new \DateTime('first day of next month'));
        $this->em()->persist($recurring);
        $brioEntity = $this->em()->find(Client::class, $brio->getId());
        $brioEntity->setOverdueRemindersDisabled(true);
        $this->em()->flush();

        $data = $this->list('/api/v1/clients', ['sort' => 'name']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['all', 'unpaid', 'overdue', 'remindersDisabled', 'recurring', 'noRecentInvoices'], array_keys($data['counts']));

        $alfaRow = $data['rows'][$alfa->getId()->toRfc4122()];
        $this->assertEquals(12.0, $alfaRow['payment']['avgDaysLate']);
        $this->assertSame(5, $alfaRow['payment']['paidCount']);
        $this->assertFalse($alfaRow['hasActiveRecurring']);
        $this->assertSame('121.00', $alfaRow['open'][0]['overdue']);

        $brioRow = $data['rows'][$brio->getId()->toRfc4122()];
        $this->assertNull($brioRow['payment']['avgDaysLate'], 'Four settled invoices are not enough to say how a client pays');
        $this->assertTrue($brioRow['hasActiveRecurring']);

        $byId = array_column($data['data'], null, 'id');
        $this->assertTrue($byId[$brio->getId()->toRfc4122()]['overdueRemindersDisabled']);

        $this->assertSame(['Brio'], $this->names($this->list('/api/v1/clients', ['hasActiveRecurring' => 1])));
        $this->assertSame(['Brio'], $this->names($this->list('/api/v1/clients', ['remindersDisabled' => 1])));
        $this->assertSame(['Alfa'], $this->names($this->list('/api/v1/clients', ['hasOverdue' => 1])));
        $this->assertSame(['Alfa', 'Brio'], $this->names($this->list('/api/v1/clients', ['sort' => 'openBalance'])));
        $this->assertSame(['Alfa', 'Brio'], $this->names($this->list('/api/v1/clients', ['type' => 'company', 'sort' => 'name'])));
        $this->assertSame([], $this->names($this->list('/api/v1/clients', ['type' => 'individual'])));
    }

    public function testStatisticSortsFollowTheFiguresOfTheRow(): void
    {
        // Small: two recent invoices, little money. Large: one recent invoice, more money.
        $small = $this->client('Small');
        $this->invoice($small, $this->today()->modify('-20 days'), '100.00', 30);
        $this->invoice($small, $this->today()->modify('-10 days'), '100.00', 30);
        $large = $this->client('Large');
        $this->invoice($large, $this->today()->modify('-30 days'), '5000.00', 30);
        // Draft: the biggest and newest invoice, which the row does not count.
        $draft = $this->client('Draft');
        $this->invoice($draft, $this->today()->modify('-1 day'), '90000.00', 30, null, 'RON', DocumentStatus::DRAFT);
        // Old: a lot of money, all of it before the twelve-month window.
        $old = $this->client('Old');
        $this->invoice($old, $this->today()->modify('-3 years'), '70000.00', 30);

        $top = fn (string $sort, int $n): array => array_slice($this->names($this->list('/api/v1/clients', ['sort' => $sort])), 0, $n);
        $this->assertSame(['Large', 'Small'], $top('mostInvoiced', 2));
        $this->assertSame(['Small', 'Large'], $top('mostInvoices', 2));
        $this->assertSame(['Small', 'Large', 'Old'], $top('recentActivity', 3));
    }

    public function testWithoutSummaryTheResponseKeepsItsShape(): void
    {
        $this->client('Plain');
        foreach (['/api/v1/clients', '/api/v1/suppliers'] as $path) {
            $data = $this->apiGet($path . '?search=' . $this->tag, $this->headers());
            $this->assertResponseIsSuccessful();
            $this->assertArrayNotHasKey('summary', $data);
            $this->assertArrayNotHasKey('counts', $data);
            $this->assertArrayNotHasKey('rows', $data);
            $this->assertArrayHasKey('hasForeignCurrencies', $data);
        }

        // An unknown sort falls back to the default instead of failing.
        $this->apiGet('/api/v1/clients?sort=nope&search=' . $this->tag, $this->headers());
        $this->assertResponseIsSuccessful();
    }
}
