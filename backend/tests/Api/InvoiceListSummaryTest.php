<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\Invoice;
use App\Enum\DocumentStatus;
use App\Enum\DocumentType;
use App\Enum\InvoiceDirection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The invoice list with withSummary=1: the figures above the list, the counts on the quick
 * filters, and the e-Factura state of each row.
 *
 * The test database keeps its rows between runs and holds fixtures, so the invoices here live in
 * a month of a random 19th-century year and in XTS, the ISO code reserved for tests. They are deleted at
 * the end.
 */
class InvoiceListSummaryTest extends ApiTestCase
{
    private string $companyId;
    private int $serial = 0;
    /** @var list<string> */
    private array $created = [];
    private string $from;
    private string $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
        // Other tests leave invoices from 1949 on, so this one keeps to the 19th century.
        $year = random_int(1801, 1899);
        $this->from = "$year-05-01";
        $this->to = "$year-05-31";
    }

    protected function tearDown(): void
    {
        if ($this->created !== []) {
            $this->em()->getConnection()->executeStatement(
                'UPDATE invoice SET deleted_at = NOW() WHERE id IN (:ids)',
                ['ids' => $this->created],
                ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
            );
        }
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function headers(): array
    {
        return ['X-Company' => $this->companyId];
    }

    /**
     * @param array{direction?: string, total?: string, paid?: string, fullyPaid?: bool, due?: string, currency?: string, upload?: string, anaf?: string, scheduled?: bool, messageId?: bool} $o
     */
    private function invoice(DocumentStatus $status, array $o = []): Invoice
    {
        $company = $this->em()->find(Company::class, Uuid::fromString($this->companyId));
        $issue = new \DateTimeImmutable($this->from . ' +9 days');
        $total = $o['total'] ?? '1210.00';
        $subtotal = bcdiv($total, '1.21', 2);
        $invoice = (new Invoice())
            ->setCompany($company)
            ->setDocumentType(DocumentType::INVOICE)
            ->setStatus($status)
            ->setDirection(($o['direction'] ?? 'outgoing') === 'incoming' ? InvoiceDirection::INCOMING : InvoiceDirection::OUTGOING)
            ->setNumber('LST' . substr(md5(uniqid('', true)), 0, 8) . (++$this->serial))
            ->setIssueDate($issue)
            ->setDueDate(new \DateTimeImmutable($o['due'] ?? $issue->modify('+30 days')->format('Y-m-d')))
            ->setCurrency($o['currency'] ?? 'XTS')
            ->setLanguage('ro')
            ->setSenderName('Test')
            ->setReceiverName('Client lista')
            ->setSubtotal($subtotal)
            ->setVatTotal(bcsub($total, $subtotal, 2))
            ->setTotal($total)
            ->setAmountPaid($o['paid'] ?? '0.00');
        if ($o['fullyPaid'] ?? false) {
            $invoice->setAmountPaid($total)->setPaidAt(new \DateTimeImmutable());
        }
        if (isset($o['upload'])) {
            $invoice->setAnafUploadId($o['upload']);
        }
        if (isset($o['anaf'])) {
            $invoice->setAnafStatus($o['anaf']);
        }
        if ($o['scheduled'] ?? false) {
            $invoice->setScheduledSendAt(new \DateTimeImmutable('+1 day'));
        }
        if ($o['messageId'] ?? false) {
            $invoice->setAnafMessageId('test-' . uniqid('', true));
        }

        $this->em()->persist($invoice);
        $this->em()->flush();
        $this->created[] = $invoice->getId()->toRfc4122();

        return $invoice;
    }

    /** @return array<string, Invoice> */
    private function seed(): array
    {
        $future = '2099-01-01';

        return [
            'draft' => $this->invoice(DocumentStatus::DRAFT),
            // Unpaid, overdue, never sent.
            'unsentOverdue' => $this->invoice(DocumentStatus::ISSUED),
            // Waiting for the automatic submission; still not sent.
            'scheduled' => $this->invoice(DocumentStatus::ISSUED, ['scheduled' => true, 'due' => $future]),
            // Partly paid and not yet due.
            'partial' => $this->invoice(DocumentStatus::VALIDATED, ['paid' => '200.00', 'due' => $future, 'upload' => '1', 'anaf' => 'ok']),
            // Partly paid and overdue: both at once.
            'partialOverdue' => $this->invoice(DocumentStatus::VALIDATED, ['paid' => '10.00', 'upload' => '2', 'anaf' => 'ok']),
            'paid' => $this->invoice(DocumentStatus::VALIDATED, ['fullyPaid' => true, 'upload' => '3', 'anaf' => 'ok']),
            'processing' => $this->invoice(DocumentStatus::SENT_TO_PROVIDER, ['upload' => '4', 'due' => $future]),
            // Rejected invoices are not owed yet, so they stay out of the balance.
            'rejected' => $this->invoice(DocumentStatus::REJECTED, ['anaf' => 'nok']),
            'cancelled' => $this->invoice(DocumentStatus::CANCELLED),
            // A storno: negative balance, never open; validated by ANAF.
            'storno' => $this->invoice(DocumentStatus::REFUND, ['total' => '-121.00', 'fullyPaid' => true, 'upload' => '5', 'anaf' => 'ok']),
            'incoming' => $this->invoice(DocumentStatus::SYNCED, ['direction' => 'incoming', 'messageId' => true]),
            'incomingManual' => $this->invoice(DocumentStatus::ISSUED, ['direction' => 'incoming', 'due' => $future]),
        ];
    }

    private function list(array $query): array
    {
        return $this->apiGet('/api/v1/invoices?' . http_build_query($query + ['dateFrom' => $this->from, 'dateTo' => $this->to]), $this->headers());
    }

    public function testCountsMatchTheFilteredList(): void
    {
        $this->seed();

        $data = $this->list(['direction' => 'outgoing', 'withSummary' => 1]);
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'all' => 10,
            'draft' => 1,
            'open' => 5,
            'partial' => 2,
            'overdue' => 2,
            'notSent' => 2,
            'rejected' => 1,
        ], $data['counts']);

        $chips = [
            'draft' => ['status' => 'draft'],
            'open' => ['paymentState' => 'open'],
            'partial' => ['paymentState' => 'partial'],
            'overdue' => ['paymentState' => 'overdue'],
            'notSent' => ['efacturaState' => 'not_sent'],
            'rejected' => ['efacturaState' => 'rejected'],
        ];
        foreach ([null, 'outgoing'] as $direction) {
            $base = $direction ? ['direction' => $direction] : [];
            $counts = $this->list($base + ['withSummary' => 1])['counts'];
            foreach ($chips as $chip => $filter) {
                $page = $this->list($base + $filter + ['limit' => 20]);
                $this->assertSame($counts[$chip], $page['total'], "chip $chip, direction " . ($direction ?? 'both'));
            }
        }
    }

    public function testIncomingHasNoSubmissionChips(): void
    {
        $this->seed();

        $data = $this->list(['direction' => 'incoming', 'withSummary' => 1]);
        $this->assertSame(['all' => 2, 'draft' => 0, 'open' => 2, 'partial' => 0, 'overdue' => 1], $data['counts']);
        $this->assertArrayNotHasKey('outgoing', $data['summary']);

        $both = $this->list(['withSummary' => 1]);
        $this->assertSame(12, $both['counts']['all']);
        $this->assertSame(2, $both['counts']['notSent'], 'only outgoing invoices are owed to ANAF');
    }

    public function testSummaryKeepsDirectionsAndCurrenciesApart(): void
    {
        $this->seed();
        // A second currency: its balance must never be added to XTS.
        $this->invoice(DocumentStatus::ISSUED, ['currency' => 'XAU', 'total' => '50.00']);

        $data = $this->list(['withSummary' => 1]);
        $summary = $data['summary'];
        $this->assertSame(['from' => $this->from, 'to' => $this->to], $summary['period']);
        $this->assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $summary['asOf']);

        $pick = static fn (array $rows, string $currency): ?array => array_values(array_filter($rows, static fn (array $r): bool => $r['currency'] === $currency))[0] ?? null;

        // Open: unsentOverdue 1210 + scheduled 1210 + partial 1010 + partialOverdue 1200 + processing 1210.
        $open = $pick($summary['outgoing']['open'], 'XTS');
        $this->assertSame('5840.00', $open['amount']);
        $this->assertSame(5, $open['invoiceCount']);
        // Overdue: unsentOverdue 1210 + partialOverdue 1200, both due 30 days after issue.
        $this->assertSame('2410.00', $open['overdueAmount']);
        $this->assertSame(2, $open['overdueCount']);
        $this->assertSame((new \DateTimeImmutable($this->from . ' +39 days'))->format('Y-m-d'), $open['oldestOverdueDueDate']);

        $this->assertSame('50.00', $pick($summary['outgoing']['open'], 'XAU')['amount']);

        // Net invoiced in the period: six invoices of 1000.00 net and the storno of -100.00.
        // Draft, cancelled and rejected stay out.
        $invoiced = $pick($summary['outgoing']['invoiced'], 'XTS');
        $this->assertSame('5900.00', $invoiced['net']);
        $this->assertSame(7, $invoiced['invoiceCount']);

        $incoming = $pick($summary['incoming']['open'], 'XTS');
        $this->assertSame('2420.00', $incoming['amount']);
        $this->assertSame(1, $incoming['overdueCount']);
    }

    public function testEfacturaStateOfEachRow(): void
    {
        $invoices = $this->seed();

        $data = $this->list(['withSummary' => 1, 'limit' => 20]);
        $states = $data['efacturaStates'];
        $expected = [
            'draft' => 'draft',
            'unsentOverdue' => 'not_sent',
            'scheduled' => 'scheduled',
            'partial' => 'validated',
            'paid' => 'validated',
            'processing' => 'processing',
            'rejected' => 'rejected',
            'cancelled' => 'cancelled',
            'storno' => 'validated',
            'incoming' => 'received',
            'incomingManual' => 'manual',
        ];
        foreach ($expected as $name => $state) {
            $this->assertSame($state, $states[$invoices[$name]->getId()->toRfc4122()] ?? null, $name);
        }
    }

    public function testUnknownStateIsRefused(): void
    {
        $this->list(['paymentState' => 'late']);
        $this->assertResponseStatusCodeSame(400);

        $this->list(['efacturaState' => 'lost']);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testListWithoutTheFlagIsUnchanged(): void
    {
        $this->seed();

        $data = $this->list([]);
        $this->assertResponseIsSuccessful();
        foreach (['data', 'total', 'page', 'limit', 'currency', 'distinctCurrencies', 'totals', 'totalCapped'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
        foreach (['summary', 'counts', 'efacturaStates'] as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }
    }
}
