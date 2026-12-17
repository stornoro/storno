<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Service\ExchangeRateService;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Every way to create an outgoing invoice in a foreign currency ends with one stored rate. BNR is
 * replaced with a file that publishes 5.1000 yesterday and 5.3000 today.
 */
class InvoiceExchangeRateApiTest extends ApiTestCase
{
    private array $h;
    private string $yesterday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot(); // buildHeaders() reboots, so the BNR stand-in is in every request
        $this->yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');

        $this->login();
        $this->h = ['X-Company' => $this->getFirstCompanyId()];
        $this->apiPost('/api/v1/document-series', ['prefix' => 'CV' . bin2hex(random_bytes(4)), 'type' => 'invoice', 'currentNumber' => 0], $this->h);
    }

    protected function buildHeaders(array $extra = []): array
    {
        $kernel = $this->client->getKernel();
        $kernel->shutdown();
        $kernel->boot();
        $cube = static fn (string $date, string $rate): string => '<Cube date="' . $date . '"><Rate currency="EUR">' . $rate . '</Rate></Cube>';
        $xml = '<DataSet><Body>' . $cube($this->yesterday, '5.1000') . $cube(date('Y-m-d'), '5.3000') . '</Body></DataSet>';
        $cache = new ArrayAdapter();
        static::getContainer()->set(ExchangeRateService::class, new ExchangeRateService(
            new MockHttpClient(static fn (): MockResponse => new MockResponse($xml)), $cache, $cache, new NullLogger(),
        ));

        return parent::buildHeaders($extra);
    }

    private function body(array $extra = []): array
    {
        $client = $this->apiPost('/api/v1/clients', [
            'name' => 'Client Curs ' . bin2hex(random_bytes(3)), 'type' => 'company', 'cui' => 'RO' . random_int(10000000, 99999999),
            'registrationNumber' => 'J40/100/2020', 'address' => 'Str. Exemplu 1', 'city' => 'Bucuresti', 'county' => 'B', 'country' => 'RO',
        ], $this->h);

        return $extra + [
            'clientId' => $client['client']['id'],
            'issueDate' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'currency' => 'EUR',
            'lines' => [[
                'description' => 'Servicii', 'quantity' => '1.00', 'unitOfMeasure' => 'buc', 'unitPrice' => '100.00',
                'vatRate' => '21.00', 'vatCategoryCode' => 'S', 'discount' => '0.00', 'discountPercent' => '0.00',
            ]],
        ];
    }

    private function invoice(string $id): array
    {
        return $this->apiGet('/api/v1/invoices/' . $id, $this->h);
    }

    private function issued(array $extra = []): string
    {
        $id = $this->apiPost('/api/v1/invoices', $this->body($extra), $this->h)['invoice']['id'];
        $result = $this->apiPost('/api/v1/invoices/' . $id . '/issue', [], $this->h);
        $this->assertResponseIsSuccessful(json_encode($result));

        return $id;
    }

    public function testIssueStoresTheRateAndTheXmlUsesIt(): void
    {
        $id = $this->issued();
        $this->assertSame('5.1000', $this->invoice($id)['exchangeRate']);

        $this->client->request('GET', '/api/v1/invoices/' . $id . '/xml', [], [], $this->buildHeaders($this->h));
        $xml = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('<cbc:TaxAmount currencyID="RON">107.10</cbc:TaxAmount>', $xml);
        $this->assertStringNotContainsString('TaxExchangeRate', $xml);
    }

    public function testExplicitRateWins(): void
    {
        $this->assertSame('5.0500', $this->invoice($this->issued(['exchangeRate' => 5.05]))['exchangeRate']);
    }

    public function testBulkStornoTakesTheRateOfTheOriginal(): void
    {
        $id = $this->issued(['exchangeRate' => 5.05]);
        $result = $this->apiPost('/api/v1/invoices/bulk-storno', ['ids' => [$id]], $this->h);
        $this->assertSame(1, $result['created'], json_encode($result));

        $rates = static::getContainer()->get('doctrine')->getConnection()->fetchFirstColumn(
            'SELECT exchange_rate FROM invoice WHERE parent_document_id = ?', [$id],
        );
        $this->assertSame(['5.0500'], $rates);
    }

    public function testProformaConversionGetsARateWhenIssued(): void
    {
        $proforma = $this->apiPost('/api/v1/proforma-invoices', $this->body(), $this->h);
        $this->assertResponseStatusCodeSame(201);
        $this->apiPost('/api/v1/proforma-invoices/' . $proforma['id'] . '/send', [], $this->h);
        $invoice = $this->apiPost('/api/v1/proforma-invoices/' . $proforma['id'] . '/convert', [], $this->h);
        $id = $invoice['invoice']['id'] ?? $invoice['id'];
        $this->apiPost('/api/v1/invoices/' . $id . '/issue', [], $this->h);
        $this->assertResponseIsSuccessful();

        $this->assertSame('5.1000', $this->invoice($id)['exchangeRate']);
    }

    public function testRecurringInvoiceStoresTheRate(): void
    {
        $body = $this->body();
        $ri = $this->apiPost('/api/v1/recurring-invoices', [
            'reference' => 'Abonament in valuta', 'documentType' => 'invoice', 'frequency' => 'monthly', 'frequencyDay' => 20,
            'nextIssuanceDate' => $body['issueDate'], 'dueDateType' => 'days', 'dueDateDays' => 15,
        ] + $body, $this->h);
        $this->assertResponseStatusCodeSame(201);
        $issued = $this->apiPost('/api/v1/recurring-invoices/' . $ri['id'] . '/issue-now', [], $this->h);
        $this->assertResponseIsSuccessful();

        $this->assertSame('5.1000', $this->invoice($issued['invoiceId'])['exchangeRate']);
    }

    public function testExchangeRatesForADate(): void
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $result = $this->apiGet('/api/v1/exchange-rates?date=' . $today, $this->h);
        $this->assertSame($this->yesterday, $result['date']);
        $this->assertSame(5.1, $result['rates']['EUR']);

        $this->apiGet('/api/v1/exchange-rates?date=2026-02-30', $this->h);
        $this->assertResponseStatusCodeSame(400);
    }
}
