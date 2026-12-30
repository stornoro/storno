<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Doctrine\DBAL\Connection;

/**
 * The plan list sells data export from Starter up. Every export endpoint refuses
 * a Freemium organization with 402 PLAN_LIMIT and serves the file on Starter.
 */
class ExportPlanGateTest extends ApiTestCase
{
    private const GET_EXPORTS = [
        '/api/v1/invoices/export/csv',
        '/api/v1/invoices/export/saga-xml',
        '/api/v1/invoices/export/receipts-saga-xml',
        '/api/v1/invoices/export/payments-saga-xml',
        '/api/v1/clients/export/csv',
        '/api/v1/clients/export/saga-xml',
        '/api/v1/suppliers/export/csv',
        '/api/v1/suppliers/export/saga-xml',
        '/api/v1/products/export/csv',
        '/api/v1/products/export/saga-xml',
    ];

    /** @var array<string, mixed>|null */
    private ?array $orgBefore = null;

    protected function tearDown(): void
    {
        if ($this->orgBefore !== null) {
            $this->db()->update('organization', [
                'plan' => $this->orgBefore['plan'],
                'trial_ends_at' => $this->orgBefore['trial_ends_at'],
                'subscription_status' => $this->orgBefore['subscription_status'],
                'stripe_subscription_id' => $this->orgBefore['stripe_subscription_id'],
            ], ['id' => $this->orgBefore['id']]);
        }
        parent::tearDown();
    }

    public function testFreemiumIsRefusedOnEveryExport(): void
    {
        $this->login();
        $this->setPlan('freemium');
        $headers = ['X-Company' => $this->getFirstCompanyId()];

        foreach (self::GET_EXPORTS as $uri) {
            $data = $this->apiGet($uri . '?dateFrom=2026-01-01&dateTo=2026-12-31', $headers);
            $this->assertResponseStatusCodeSame(402, $uri);
            $this->assertSame('PLAN_LIMIT', $data['code'] ?? null, $uri);
            $this->assertSame('Export is not available on your plan.', $data['error'] ?? null, $uri);
        }

        $posts = [
            '/api/v1/invoices/export/zip' => ['ids' => ['00000000-0000-7000-8000-000000000001']],
            '/api/v1/invoices/export/efactura-zip' => ['direction' => 'outgoing', 'dateFrom' => '2026-01-01', 'dateTo' => '2026-12-31'],
            '/api/v1/accounting-export/zip' => ['target' => 'saga', 'dateFrom' => '2026-01-01', 'dateTo' => '2026-12-31'],
        ];
        foreach ($posts as $uri => $body) {
            $data = $this->apiPost($uri, $body, $headers);
            $this->assertResponseStatusCodeSame(402, $uri);
            $this->assertSame('PLAN_LIMIT', $data['code'] ?? null, $uri);
        }

        $this->apiGet('/api/v1/exports/00000000-0000-7000-8000-000000000001.zip', $headers);
        $this->assertResponseStatusCodeSame(402);
    }

    public function testStarterGetsTheFiles(): void
    {
        $this->login();
        $this->setPlan('starter');
        $companyId = $this->getFirstCompanyId();
        $headers = $this->buildHeaders(['X-Company' => $companyId]);

        foreach (self::GET_EXPORTS as $uri) {
            $this->client->request('GET', $uri . '?dateFrom=2026-01-01&dateTo=2026-12-31', [], [], $headers);
            $this->assertResponseStatusCodeSame(200, $uri);
            $type = (string) $this->client->getResponse()->headers->get('Content-Type');
            $this->assertMatchesRegularExpression('#text/csv|application/xml#', $type, $uri);
            $this->assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'), $uri);
        }

        $this->client->request('POST', '/api/v1/accounting-export/zip', [], [], $headers, json_encode(['target' => 'saga', 'dateFrom' => '2026-01-01', 'dateTo' => '2026-12-31']));
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('application/zip', $this->client->getResponse()->headers->get('Content-Type'));
        $this->assertStringStartsWith("PK", $this->client->getInternalResponse()->getContent());

        // Past the plan gate the e-Factura archive reaches its own checks: an empty period is a 404.
        $data = $this->apiPost('/api/v1/invoices/export/efactura-zip', ['direction' => 'outgoing', 'dateFrom' => '2033-01-01', 'dateTo' => '2033-01-31'], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('error.invoice.no_invoices_for_period', $data['messageKey'] ?? null);

        $list = $this->apiGet('/api/v1/invoices?limit=2', ['X-Company' => $companyId]);
        $ids = array_column($list['data'], 'id');
        $this->assertNotEmpty($ids, 'The first company has no invoice to archive.');
        $this->apiPost('/api/v1/invoices/export/zip', ['ids' => $ids], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(202);
    }

    private function setPlan(string $plan): void
    {
        $orgId = $this->db()->fetchOne(
            'SELECT m.organization_id FROM organization_membership m JOIN user u ON u.id = m.user_id WHERE u.email = ? LIMIT 1',
            ['admin@localhost.com'],
        );
        $this->orgBefore ??= $this->db()->fetchAssociative('SELECT id, plan, trial_ends_at, subscription_status, stripe_subscription_id FROM organization WHERE id = ?', [$orgId]) ?: null;
        $this->db()->update('organization', [
            'plan' => $plan, 'trial_ends_at' => null, 'subscription_status' => null, 'stripe_subscription_id' => null,
        ], ['id' => $orgId]);
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }
}
