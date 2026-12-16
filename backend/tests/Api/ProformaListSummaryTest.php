<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\ProformaInvoice;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use App\Enum\ProformaStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The proforma list page: blocks above the list, counts on the quick filters and the filters behind
 * them. The test database keeps rows from other tests, so counts are compared before and after,
 * and the amounts use the ISO test currency XTS, which nothing else writes.
 */
class ProformaListSummaryTest extends ApiTestCase
{
    private string $companyId;
    /** @var list<string> */
    private array $proformaIds = [];
    /** @var list<string> */
    private array $invoiceIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
    }

    protected function tearDown(): void
    {
        // Soft delete, like the app: the list and the counts leave these rows out.
        $conn = $this->em()->getConnection();
        foreach ($this->proformaIds as $id) {
            $conn->executeStatement('UPDATE proforma_invoice SET deleted_at = NOW() WHERE id = ?', [$id]);
        }
        foreach ($this->invoiceIds as $id) {
            $conn->executeStatement('UPDATE invoice SET deleted_at = NOW() WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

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

    private function client(): Client
    {
        $cui = (string) random_int(10000000, 99999999);
        $client = (new Client())->setCompany($this->company())->setType('company')->setName('Client Proforma ' . $cui . ' SRL')->setCui($cui)->setCountry('RO');
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    private function proforma(Client $client, ProformaStatus $status, string $total, ?string $validUntil, ?Invoice $converted = null): ProformaInvoice
    {
        $proforma = (new ProformaInvoice())
            ->setCompany($this->company())
            ->setClient($this->em()->find(Client::class, $client->getId()))
            ->setNumber('PLS' . substr(md5(uniqid('', true)), 0, 10))
            ->setStatus($status)
            ->setCurrency('XTS')
            ->setIssueDate(new \DateTime('today -10 days'))
            ->setValidUntil($validUntil !== null ? new \DateTime($validUntil) : null)
            ->setSubtotal($total)
            ->setVatTotal('0.00')
            ->setTotal($total)
            ->setLanguage('ro');
        if ($converted !== null) {
            $proforma->setConvertedInvoice($this->em()->find(Invoice::class, $converted->getId()));
        }
        $this->em()->persist($proforma);
        $this->em()->flush();
        $this->proformaIds[] = $proforma->getId()->toRfc4122();

        return $proforma;
    }

    private function invoice(Client $client): Invoice
    {
        $client = $this->em()->find(Client::class, $client->getId());
        $invoice = (new Invoice())
            ->setCompany($this->company())
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus(DocumentStatus::ISSUED)
            ->setDirection(InvoiceDirection::OUTGOING)
            ->setNumber('PLSF' . substr(md5(uniqid('', true)), 0, 8))
            ->setIssueDate(new \DateTimeImmutable('today'))
            ->setDueDate(new \DateTimeImmutable('today +10 days'))
            ->setCurrency('XTS')
            ->setLanguage('ro')
            ->setClient($client)
            ->setReceiverCif($client->getCui())
            ->setReceiverName($client->getName())
            ->setSenderName($this->company()->getName())
            ->setSubtotal('10.00')->setVatTotal('0.00')->setTotal('10.00');
        $this->em()->persist($invoice);
        $this->em()->flush();
        $this->invoiceIds[] = $invoice->getId()->toRfc4122();

        return $invoice;
    }

    private function summary(): array
    {
        $data = $this->apiGet('/api/v1/proforma-invoices?withSummary=1&limit=1', $this->headers());
        $this->assertResponseIsSuccessful();

        return $data;
    }

    /** The XTS amount of a block, 0 when the block has no XTS entry. */
    private static function xts(array $block): float
    {
        foreach ($block['totals'] as $t) {
            if ($t['currency'] === 'XTS') {
                return (float) $t['amount'];
            }
        }

        return 0.0;
    }

    /** Ids on the list for these query parameters, all pages. */
    private function idsFor(string $query): array
    {
        $ids = [];
        for ($page = 1; $page < 50; $page++) {
            $data = $this->apiGet('/api/v1/proforma-invoices?limit=100&page=' . $page . ($query !== '' ? '&' . $query : ''), $this->headers());
            $this->assertResponseIsSuccessful();
            foreach ($data['data'] as $row) {
                $ids[] = $row['id'];
            }
            if (count($data['data']) < 100) {
                break;
            }
        }

        return $ids;
    }

    public function testSummaryIsOnlySentWhenAskedFor(): void
    {
        $plain = $this->apiGet('/api/v1/proforma-invoices?limit=1', $this->headers());
        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('summary', $plain);
        $this->assertArrayNotHasKey('counts', $plain);

        $withSummary = $this->summary();
        $this->assertSame(['awaitingResponse', 'acceptedNotInvoiced', 'expiringSoon'], array_keys($withSummary['summary']));
        $this->assertSame(['all', 'drafts', 'awaitingResponse', 'acceptedNotInvoiced', 'expiringSoon', 'expired', 'invoiced'], array_keys($withSummary['counts']));
    }

    public function testBlocksAndCountsFollowTheProformas(): void
    {
        $before = $this->summary();
        $client = $this->client();
        $today = new \DateTimeImmutable('today');

        $this->proforma($client, ProformaStatus::DRAFT, '10.00', null);
        $this->proforma($client, ProformaStatus::SENT, '100.00', null);
        $expiring = $this->proforma($client, ProformaStatus::SENT, '50.00', $today->modify('+3 days')->format('Y-m-d'));
        $this->proforma($client, ProformaStatus::ACCEPTED, '200.00', null);
        $expired = $this->proforma($client, ProformaStatus::ACCEPTED, '70.00', $today->modify('-1 day')->format('Y-m-d'));
        // Past their validity but closed: not expired work, and the converted one counts as invoiced.
        $this->proforma($client, ProformaStatus::CANCELLED, '30.00', $today->modify('-1 day')->format('Y-m-d'));
        $this->proforma($client, ProformaStatus::REJECTED, '40.00', $today->modify('+2 days')->format('Y-m-d'));
        $this->proforma($client, ProformaStatus::CONVERTED, '20.00', $today->modify('-2 days')->format('Y-m-d'), $this->invoice($client));

        $after = $this->summary();
        $delta = static fn (string $key): int => $after['counts'][$key] - $before['counts'][$key];

        $this->assertSame(8, $delta('all'));
        $this->assertSame(1, $delta('drafts'));
        $this->assertSame(2, $delta('awaitingResponse'));
        $this->assertSame(2, $delta('acceptedNotInvoiced'));
        $this->assertSame(1, $delta('expiringSoon'), 'the rejected one expiring in two days is left out');
        $this->assertSame(1, $delta('expired'), 'cancelled and converted proformas past their date are left out');
        $this->assertSame(1, $delta('invoiced'));

        $this->assertSame($after['counts']['awaitingResponse'], $after['summary']['awaitingResponse']['count']);
        $this->assertEqualsWithDelta(150.0, self::xts($after['summary']['awaitingResponse']) - self::xts($before['summary']['awaitingResponse']), 0.001);
        $this->assertEqualsWithDelta(270.0, self::xts($after['summary']['acceptedNotInvoiced']) - self::xts($before['summary']['acceptedNotInvoiced']), 0.001);
        $this->assertEqualsWithDelta(50.0, self::xts($after['summary']['expiringSoon']) - self::xts($before['summary']['expiringSoon']), 0.001);
        $this->assertLessThanOrEqual($today->modify('+3 days')->format('Y-m-d'), $after['summary']['expiringSoon']['firstValidUntil']);
        $this->assertGreaterThanOrEqual($today->format('Y-m-d'), $after['summary']['expiringSoon']['firstValidUntil']);

        // The new filter values return what the chips count.
        $this->assertContains($expiring->getId()->toRfc4122(), $this->idsFor('expiringSoon=1'));
        $unresolved = $this->idsFor('expired=unresolved');
        $this->assertContains($expired->getId()->toRfc4122(), $unresolved);
        $this->assertSame([$expired->getId()->toRfc4122()], array_values(array_intersect($this->proformaIds, $unresolved)));
    }

    public function testEveryChipFilterReturnsAsManyRowsAsItsCount(): void
    {
        $client = $this->client();
        $today = new \DateTimeImmutable('today');
        $this->proforma($client, ProformaStatus::SENT, '15.00', $today->modify('+1 day')->format('Y-m-d'));
        $this->proforma($client, ProformaStatus::ACCEPTED, '25.00', $today->modify('-5 days')->format('Y-m-d'));
        $this->proforma($client, ProformaStatus::CANCELLED, '35.00', $today->modify('-5 days')->format('Y-m-d'));

        $counts = $this->summary()['counts'];
        $chips = [
            'all' => '',
            'drafts' => 'status=draft',
            'awaitingResponse' => 'status=sent',
            'acceptedNotInvoiced' => 'status=accepted&convertedToInvoice=no',
            'expiringSoon' => 'expiringSoon=1',
            'expired' => 'expired=unresolved',
            'invoiced' => 'convertedToInvoice=yes',
        ];
        foreach ($chips as $key => $query) {
            $data = $this->apiGet('/api/v1/proforma-invoices?limit=1' . ($query !== '' ? '&' . $query : ''), $this->headers());
            $this->assertSame($counts[$key], $data['total'], "chip $key");
        }

        // The old value still means "validity date in the past", whatever the status.
        $this->assertGreaterThan($counts['expired'], $this->apiGet('/api/v1/proforma-invoices?limit=1&expired=yes', $this->headers())['total']);
    }

    public function testRowsCarryTheConvertedInvoice(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client);
        $converted = $this->proforma($client, ProformaStatus::CONVERTED, '20.00', null, $invoice);
        $open = $this->proforma($client, ProformaStatus::SENT, '20.00', null);

        $rows = [];
        foreach ($this->apiGet('/api/v1/proforma-invoices?limit=100&currency=XTS&search=' . urlencode($client->getCui()), $this->headers())['data'] as $row) {
            $rows[$row['id']] = $row;
        }

        $this->assertSame($invoice->getId()->toRfc4122(), $rows[$converted->getId()->toRfc4122()]['convertedInvoiceId']);
        $this->assertSame($invoice->getNumber(), $rows[$converted->getId()->toRfc4122()]['convertedInvoiceNumber']);
        $this->assertNull($rows[$open->getId()->toRfc4122()]['convertedInvoiceId']);
        $this->assertSame($client->getCui(), $rows[$open->getId()->toRfc4122()]['client']['cui']);
    }

    public function testPagesDoNotRepeatRowsWhenSortValuesTie(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 6; $i++) {
            $this->proforma($client, ProformaStatus::SENT, '5.00', null);
        }

        $seen = [];
        for ($page = 1; $page <= 3; $page++) {
            $data = $this->apiGet('/api/v1/proforma-invoices?limit=2&sort=status&order=asc&currency=XTS&search=' . urlencode($client->getCui()) . '&page=' . $page, $this->headers());
            foreach ($data['data'] as $row) {
                $this->assertNotContains($row['id'], $seen, 'a row came back on two pages');
                $seen[] = $row['id'];
            }
        }
        $this->assertCount(6, $seen);
    }
}
