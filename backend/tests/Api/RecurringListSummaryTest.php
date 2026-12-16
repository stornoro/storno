<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Client;
use App\Entity\Company;
use App\Entity\Invoice;
use App\Entity\RecurringInvoice;
use App\Repository\RecurringInvoiceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\Uid\Uuid;

/**
 * The recurring invoice list page: blocks above the list, counts on the quick filters, the filters
 * behind them, and the failed attempt kept on the template. The test database keeps rows from
 * other tests, so counts are compared before and after, and the amounts use the ISO test currency
 * XTS, which nothing else writes.
 */
class RecurringListSummaryTest extends ApiTestCase
{
    private string $companyId;
    /** @var list<string> */
    private array $templateIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
    }

    protected function tearDown(): void
    {
        $conn = $this->em()->getConnection();
        foreach ($this->templateIds as $id) {
            $conn->executeStatement('UPDATE recurring_invoice SET deleted_at = NOW() WHERE id = ?', [$id]);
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

    private function client(string $status = Client::STATUS_ACTIVE): Client
    {
        $cui = (string) random_int(10000000, 99999999);
        $client = (new Client())->setCompany($this->company())->setType('company')->setName('Client Recurent ' . $cui . ' SRL')->setCui($cui)->setCountry('RO')->setStatus($status);
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    /** A template whose one line costs $amount with no VAT, so its total is $amount. */
    private function template(array $overrides = [], string $amount = '100.00'): array
    {
        $data = $this->apiPost('/api/v1/recurring-invoices', array_merge([
            'reference' => 'Sablon lista ' . substr(md5(uniqid('', true)), 0, 6),
            'documentType' => 'invoice',
            'currency' => 'XTS',
            'frequency' => 'monthly',
            'frequencyDay' => 15,
            'nextIssuanceDate' => (new \DateTimeImmutable('today +20 days'))->format('Y-m-d'),
            'dueDateType' => 'days',
            'dueDateDays' => 15,
            'lines' => [[
                'description' => 'Abonament', 'quantity' => '1.00', 'unitOfMeasure' => 'buc', 'unitPrice' => $amount,
                'vatRate' => '0.00', 'vatCategoryCode' => 'E', 'discount' => '0.00', 'discountPercent' => '0.00',
            ]],
        ], $overrides), $this->headers());
        $this->assertResponseStatusCodeSame(201);
        $this->templateIds[] = $data['id'];

        return $data;
    }

    private function summary(): array
    {
        $data = $this->apiGet('/api/v1/recurring-invoices?withSummary=1&limit=1', $this->headers());
        $this->assertResponseIsSuccessful();

        return $data;
    }

    /** @param list<array{currency: string, amount: string}> $totals */
    private static function xts(array $totals): float
    {
        foreach ($totals as $t) {
            if ($t['currency'] === 'XTS') {
                return (float) $t['amount'];
            }
        }

        return 0.0;
    }

    public function testSummaryIsOnlySentWhenAskedFor(): void
    {
        $plain = $this->apiGet('/api/v1/recurring-invoices?limit=1', $this->headers());
        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('summary', $plain);
        $this->assertArrayNotHasKey('counts', $plain);

        $withSummary = $this->summary();
        $this->assertSame(['active', 'dueSoon', 'failed'], array_keys($withSummary['summary']));
        $this->assertSame(['all', 'active', 'paused', 'dueSoon', 'overdue', 'failed'], array_keys($withSummary['counts']));
    }

    public function testMonthlyEstimateAndDueSoonFollowTheTemplates(): void
    {
        $before = $this->summary();
        $today = new \DateTimeImmutable('today');

        // 120 a week is 120 * 52 / 12 = 520 a month; 300 a quarter is 100 a month.
        $weekly = $this->template(['frequency' => 'weekly', 'frequencyDay' => 3, 'nextIssuanceDate' => $today->modify('+2 days')->format('Y-m-d')], '120.00');
        $this->template(['frequency' => 'quarterly', 'frequencyDay' => 10, 'nextIssuanceDate' => $today->modify('+40 days')->format('Y-m-d')], '300.00');
        // A one-off does not repeat and stays out of the monthly estimate, but it is due soon.
        $this->template(['frequency' => 'once', 'frequencyDay' => 5, 'nextIssuanceDate' => $today->modify('+5 days')->format('Y-m-d')], '1000.00');
        // Paused: counted as paused, left out of every amount.
        $paused = $this->template(['nextIssuanceDate' => $today->modify('+1 day')->format('Y-m-d')], '999.00');
        $this->apiPost('/api/v1/recurring-invoices/' . $paused['id'] . '/toggle', [], $this->headers());
        $this->assertResponseIsSuccessful();

        $after = $this->summary();
        $delta = static fn (string $key): int => $after['counts'][$key] - $before['counts'][$key];

        $this->assertSame(4, $delta('all'));
        $this->assertSame(3, $delta('active'));
        $this->assertSame(1, $delta('paused'));
        $this->assertSame(2, $delta('dueSoon'));
        $this->assertSame(0, $delta('overdue'));
        $this->assertSame($after['counts']['active'], $after['summary']['active']['count']);
        $this->assertSame($after['counts']['dueSoon'], $after['summary']['dueSoon']['count']);

        $this->assertEqualsWithDelta(620.0, self::xts($after['summary']['active']['monthlyTotals']) - self::xts($before['summary']['active']['monthlyTotals']), 0.011);
        $this->assertEqualsWithDelta(1120.0, self::xts($after['summary']['dueSoon']['totals']) - self::xts($before['summary']['dueSoon']['totals']), 0.001);
        $this->assertNotNull($after['summary']['dueSoon']['next']);
        $this->assertLessThanOrEqual($today->modify('+2 days')->format('Y-m-d'), $after['summary']['dueSoon']['next']['nextIssuanceDate']);

        $dueIds = array_column($this->apiGet('/api/v1/recurring-invoices?limit=100&due=soon&currency=XTS&search=' . urlencode($weekly['reference']), $this->headers())['data'], 'id');
        $this->assertSame([$weekly['id']], $dueIds);
    }

    public function testEveryChipFilterReturnsAsManyRowsAsItsCount(): void
    {
        $today = new \DateTimeImmutable('today');
        $this->template(['nextIssuanceDate' => $today->modify('+3 days')->format('Y-m-d')]);
        $late = $this->template();
        // The API refuses a past date, so the template is moved back in the database.
        $this->em()->getConnection()->executeStatement('UPDATE recurring_invoice SET next_issuance_date = ? WHERE id = ?', [$today->modify('-4 days')->format('Y-m-d'), $late['id']]);

        $counts = $this->summary()['counts'];
        $this->assertGreaterThanOrEqual(1, $counts['overdue']);
        $chips = [
            'all' => '',
            'active' => 'isActive=true',
            'paused' => 'isActive=false',
            'dueSoon' => 'due=soon',
            'overdue' => 'due=past',
            'failed' => 'failed=1',
        ];
        foreach ($chips as $key => $query) {
            $data = $this->apiGet('/api/v1/recurring-invoices?limit=1' . ($query !== '' ? '&' . $query : ''), $this->headers());
            $this->assertSame($counts[$key], $data['total'], "chip $key");
        }
    }

    public function testAFailedIssueIsKeptUntilTheNextSuccess(): void
    {
        $client = $this->client(Client::STATUS_BLOCKED);
        $template = $this->template(['clientId' => $client->getId()->toRfc4122(), 'nextIssuanceDate' => (new \DateTimeImmutable('today'))->format('Y-m-d')]);
        $this->assertNull($template['lastFailedAt']);

        $before = $this->summary()['counts']['failed'];
        $error = $this->apiPost('/api/v1/recurring-invoices/' . $template['id'] . '/issue-now', [], $this->headers());
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('blocat', $error['error']);

        $after = $this->summary();
        $this->assertSame($before + 1, $after['counts']['failed']);
        $this->assertSame($template['id'], $after['summary']['failed']['latest']['id']);
        $this->assertStringContainsString('blocat', $after['summary']['failed']['latest']['lastFailureReason']);

        $rows = $this->apiGet('/api/v1/recurring-invoices?limit=100&failed=1&search=' . urlencode($template['reference']), $this->headers())['data'];
        $this->assertSame([$template['id']], array_column($rows, 'id'));
        $this->assertNotNull($rows[0]['lastFailedAt']);
        $this->assertStringContainsString('blocat', $rows[0]['lastFailureReason']);
        $this->assertArrayHasKey('lastInvoiceId', $rows[0]);

        // The client is unblocked and the next attempt works: the failure is cleared.
        $this->em()->getConnection()->executeStatement('UPDATE client SET status = ? WHERE id = ?', [Client::STATUS_ACTIVE, $client->getId()->toRfc4122()]);
        $issued = $this->apiPost('/api/v1/recurring-invoices/' . $template['id'] . '/issue-now', [], $this->headers());
        $this->assertResponseIsSuccessful();

        $detail = $this->apiGet('/api/v1/recurring-invoices/' . $template['id'], $this->headers());
        $this->assertNull($detail['lastFailedAt']);
        $this->assertNull($detail['lastFailureReason']);
        $this->assertSame($issued['invoiceId'], $detail['lastInvoiceId']);
        $this->assertSame($before, $this->summary()['counts']['failed']);

        // The failed attempt left a draft behind (the invoice is created before it is issued).
        $this->em()->getConnection()->executeStatement('UPDATE invoice SET deleted_at = NOW() WHERE client_id = ?', [$client->getId()->toRfc4122()]);
    }

    public function testTheListLoadsTheLinesOfAPageAtOnce(): void
    {
        $this->template();
        $this->template();
        $this->em()->clear();

        $result = static::getContainer()->get(RecurringInvoiceRepository::class)->findByCompanyPaginated($this->company(), [], 1, 20);
        $this->assertNotEmpty($result['data']);
        foreach ($result['data'] as $ri) {
            $this->assertInstanceOf(RecurringInvoice::class, $ri);
            $lines = $ri->getLines();
            $this->assertTrue(!$lines instanceof PersistentCollection || $lines->isInitialized(), 'the lines of a row are loaded with the page');
        }
    }
}
