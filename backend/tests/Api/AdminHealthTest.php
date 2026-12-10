<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Message\ValidateViesMessage;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Uid\Uuid;

/**
 * Platform health for the super admin (/api/v1/admin/health/*) and the redacted system health
 * for everyone else. Every row is seeded here with placeholder data and removed in tearDown,
 * since the test database is shared.
 */
final class AdminHealthTest extends ApiTestCase
{
    private const ROUTES = [
        '/api/v1/admin/health/summary',
        '/api/v1/admin/health/anaf',
        '/api/v1/admin/health/anaf/00000000-0000-7000-8000-000000000000',
        '/api/v1/admin/health/queue',
        '/api/v1/admin/health/failures?kind=webhook',
    ];

    /** @var list<array{0: string, 1: string}> table => id, deleted in reverse order */
    private array $created = [];
    /** @var list<int> */
    private array $messageIds = [];

    private string $orgId;
    private string $problemCompanyId;
    private string $healthyCompanyId;
    private int $problemCif;

    protected function tearDown(): void
    {
        $db = $this->db();
        foreach (array_reverse($this->created) as [$table, $id]) {
            $db->executeStatement('DELETE FROM `' . $table . '` WHERE id = :id', ['id' => $id]);
        }
        foreach ($this->messageIds as $id) {
            $db->executeStatement('DELETE FROM messenger_messages WHERE id = :id', ['id' => $id]);
        }
        $this->created = [];
        $this->messageIds = [];
        parent::tearDown();
    }

    public function testEveryRouteIsForbiddenToANormalUser(): void
    {
        $this->login('user@localhost.com');

        foreach (self::ROUTES as $route) {
            $this->apiGet($route);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $route);
        }
    }

    public function testEveryRouteRequiresAuthentication(): void
    {
        foreach (self::ROUTES as $route) {
            $this->apiGet($route);
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $route);
        }
    }

    public function testSummaryCountsSeededProblems(): void
    {
        $this->login('superadmin@storno.ro');
        $before = $this->apiGet('/api/v1/admin/health/summary');
        self::assertResponseIsSuccessful();

        $this->seed();
        $after = $this->apiGet('/api/v1/admin/health/summary');
        self::assertResponseIsSuccessful();

        foreach (['tokensExpired', 'companiesTokenExpired', 'companiesSyncStale', 'companiesSpvError',
            'invoicesRejected', 'einvoiceSubmissionsFailed', 'etransportFailed', 'declarationsFailed'] as $key) {
            self::assertIsInt($after['anaf'][$key], $key);
            self::assertGreaterThanOrEqual($before['anaf'][$key] + 1, $after['anaf'][$key], $key);
        }
        self::assertIsInt($after['anaf']['tokensExpiringSoon']);
        self::assertIsInt($after['anaf']['companiesTokenExpiringSoon']);

        self::assertGreaterThanOrEqual($before['queue']['failed'] + 1, $after['queue']['failed']);
        self::assertArrayHasKey('pending', $after['queue']);
        self::assertTrue($after['queue']['pending'] === null || is_int($after['queue']['pending']));

        foreach (['webhook', 'import', 'backup', 'push'] as $kind) {
            self::assertGreaterThanOrEqual($before['failures'][$kind] + 1, $after['failures'][$kind], $kind);
        }

        self::assertSame(30, $after['windows']['anafDays']);
        self::assertSame(7, $after['windows']['failuresDays']);
        self::assertNotEmpty($after['generatedAt']);
    }

    public function testAnafListShowsEveryProblemKind(): void
    {
        $this->login('superadmin@storno.ro');
        $this->seed();

        $list = $this->apiGet('/api/v1/admin/health/anaf?search=' . $this->problemCif);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $list['total']);
        self::assertSame(1, $list['page']);
        self::assertSame(30, $list['days']);
        self::assertNull($list['problem']);

        $row = $list['data'][0];
        self::assertSame($this->problemCompanyId, $row['company']['id']);
        self::assertSame($this->problemCif, $row['company']['cif']);
        self::assertSame($this->orgId, $row['organization']['id']);
        self::assertStringStartsWith('health-owner-', $row['organization']['ownerEmail']);
        self::assertSame(['token', 'sync', 'spv', 'invoices', 'etransport', 'declarations'], $row['problems']);

        self::assertSame('expired', $row['token']['state']);
        self::assertNotNull($row['token']['expireAt']);
        self::assertFalse($row['token']['exclusive']);
        self::assertTrue($row['sync']['enabled']);
        self::assertTrue($row['sync']['stale']);
        self::assertSame('Acces SPV refuzat (test)', $row['spv']['accessError']);
        self::assertNotNull($row['spv']['accessErrorAt']);

        self::assertSame(1, $row['invoices']['rejected']);
        self::assertSame('Eroare validare factura (test)', $row['invoices']['lastError']);
        self::assertSame(1, $row['einvoiceSubmissions']['failed']);
        self::assertSame('Eroare incarcare (test)', $row['einvoiceSubmissions']['lastError']);
        self::assertSame(1, $row['etransport']['failed']);
        self::assertSame('Aviz respins (test)', $row['etransport']['lastError']);
        self::assertSame(1, $row['declarations']['failed']);
        self::assertSame('Declaratie respinsa (test)', $row['declarations']['lastError']);

        foreach (['token', 'sync', 'spv', 'invoices', 'etransport', 'declarations'] as $problem) {
            $filtered = $this->apiGet('/api/v1/admin/health/anaf?problem=' . $problem . '&search=' . $this->problemCif);
            self::assertSame(1, $filtered['total'], $problem);
            self::assertSame($problem, $filtered['problem']);
        }

        // The healthy company of the same organization (exclusive, bound to a valid token) is not listed.
        $healthy = $this->apiGet('/api/v1/admin/health/anaf?search=' . urlencode('Firma Sanatoasa ' . $this->suffix()));
        self::assertSame(0, $healthy['total']);

        // Outside the window the documents no longer count.
        $this->db()->executeStatement(
            'UPDATE invoice SET updated_at = :old, created_at = :old WHERE company_id = :id',
            ['old' => (new \DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), 'id' => $this->problemCompanyId],
        );
        $narrow = $this->apiGet('/api/v1/admin/health/anaf?problem=invoices&search=' . $this->problemCif);
        self::assertSame(1, $narrow['total'], 'the failed submission still counts');
        self::assertSame(0, $narrow['data'][0]['invoices']['rejected']);
        $wide = $this->apiGet('/api/v1/admin/health/anaf?days=60&search=' . $this->problemCif);
        self::assertSame(1, $wide['data'][0]['invoices']['rejected']);

        $this->apiGet('/api/v1/admin/health/anaf?problem=nonsense');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testAnafDetailListsFailingDocumentsAndTokenCandidates(): void
    {
        $this->login('superadmin@storno.ro');
        $this->seed();

        $detail = $this->apiGet('/api/v1/admin/health/anaf/' . $this->problemCompanyId);
        self::assertResponseIsSuccessful();
        self::assertSame($this->problemCompanyId, $detail['company']['id']);
        self::assertSame(30, $detail['days']);

        self::assertCount(1, $detail['token']['candidates']);
        $candidate = $detail['token']['candidates'][0];
        self::assertSame('expired', $candidate['state']);
        self::assertTrue($candidate['validatedForCif']);
        self::assertFalse($candidate['hasRefreshToken']);

        $docs = $detail['documents'];
        self::assertSame('FT-HEALTH-1', $docs['invoices'][0]['number']);
        self::assertSame('rejected', $docs['invoices'][0]['status']);
        self::assertSame('validation_failed', $docs['invoices'][0]['anafStatus']);
        self::assertSame('Eroare validare factura (test)', $docs['invoices'][0]['errorMessage']);
        self::assertSame('error', $docs['einvoiceSubmissions'][0]['status']);
        self::assertSame('FT-HEALTH-1', $docs['einvoiceSubmissions'][0]['number']);
        self::assertSame('AV-HEALTH-1', $docs['etransport'][0]['number']);
        self::assertSame('nok', $docs['etransport'][0]['status']);
        self::assertSame('D300 2026-10', $docs['declarations'][0]['number']);
        self::assertSame('error', $docs['declarations'][0]['status']);

        // Exclusive mode: only the bound token counts, the expired shared one does not.
        $healthy = $this->apiGet('/api/v1/admin/health/anaf/' . $this->healthyCompanyId);
        self::assertSame('valid', $healthy['token']['state']);
        self::assertTrue($healthy['token']['exclusive']);
        self::assertCount(1, $healthy['token']['candidates']);
        self::assertTrue($healthy['token']['candidates'][0]['exclusive']);
        self::assertSame([], $healthy['problems']);

        $this->apiGet('/api/v1/admin/health/anaf/' . Uuid::v7()->toRfc4122());
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->apiGet('/api/v1/admin/health/anaf/not-a-uuid');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testQueueDecodesFailedMessages(): void
    {
        $this->login('superadmin@storno.ro');
        $this->seed();

        $queue = $this->apiGet('/api/v1/admin/health/queue');
        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(1, $queue['failed']);
        self::assertSame('doctrine', $queue['asyncTransport']);
        self::assertIsInt($queue['pending']);

        $mine = array_values(array_filter($queue['messages'], fn (array $m) => $m['id'] === $this->messageIds[0]));
        self::assertCount(1, $mine);
        self::assertSame(ValidateViesMessage::class, $mine[0]['messageClass']);
        self::assertSame(\RuntimeException::class, $mine[0]['errorClass']);
        self::assertSame('Serviciu indisponibil "test"; cod 7', $mine[0]['errorMessage']);
        self::assertSame(3, $mine[0]['retryCount']);
        self::assertSame('async', $mine[0]['originalTransport']);
        self::assertNotNull($mine[0]['failedAt']);

        $classes = array_column($queue['byClass'], 'count', 'messageClass');
        self::assertGreaterThanOrEqual(1, $classes[ValidateViesMessage::class] ?? 0);
        self::assertIsInt($queue['byClassScanned']);
        self::assertIsBool($queue['byClassTruncated']);
    }

    public function testFailuresListEveryKind(): void
    {
        $this->login('superadmin@storno.ro');
        $this->seed();

        $expected = [
            'webhook' => 'Connection refused (test)',
            'import' => 'row 3, cif: CIF invalid (test)',
            'backup' => 'Disk full (test)',
            'push' => 'Device token expired (test)',
        ];

        foreach ($expected as $kind => $error) {
            $list = $this->apiGet('/api/v1/admin/health/failures?kind=' . $kind . '&limit=20');
            self::assertResponseIsSuccessful();
            self::assertSame($kind, $list['kind']);
            self::assertSame(7, $list['days']);
            $mine = array_values(array_filter($list['data'], fn (array $r) => ($r['company']['id'] ?? null) === $this->problemCompanyId));
            self::assertNotEmpty($mine, $kind);
            self::assertSame($error, $mine[0]['error'], $kind);
            self::assertSame($this->orgId, $mine[0]['organization']['id'], $kind);
            self::assertSame($this->problemCif, $mine[0]['company']['cif'], $kind);
            self::assertArrayHasKey('details', $mine[0]);
        }

        $webhook = $this->apiGet('/api/v1/admin/health/failures?kind=webhook&limit=20');
        $row = current(array_filter($webhook['data'], fn (array $r) => ($r['company']['id'] ?? null) === $this->problemCompanyId));
        self::assertSame('https://hooks.example.test/storno', $row['details']['url'], 'the query string is dropped');

        $this->apiGet('/api/v1/admin/health/failures');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        $this->apiGet('/api/v1/admin/health/failures?kind=other');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testSystemHealthHidesDiagnosticsFromNonAdmins(): void
    {
        $this->login('user@localhost.com');
        $data = $this->apiGet('/api/v1/system/health');

        // The update banner reads these three.
        self::assertArrayHasKey('version', $data);
        self::assertArrayHasKey('latestVersion', $data);
        self::assertArrayHasKey('updateAvailable', $data);
        self::assertArrayHasKey('status', $data);

        self::assertNotEmpty($data['checks']);
        foreach ($data['checks'] as $name => $check) {
            self::assertSame([], array_diff(array_keys($check), ['ok', 'warning']), $name);
        }
        self::assertStringNotContainsString('"error"', (string) $this->client->getResponse()->getContent());
    }

    public function testSystemHealthFailedCountReadsTheFailedQueue(): void
    {
        $this->login('superadmin@storno.ro');
        $before = $this->apiGet('/api/v1/system/health')['checks']['messenger'];
        self::assertArrayHasKey('pending', $before);

        $this->insertFailedMessage();
        // A message still on the async queue that was retried once is pending, not failed.
        $this->messageIds[] = $this->insertMessage('async', '{"redelivery_count":1}', 'x');

        $after = $this->apiGet('/api/v1/system/health')['checks']['messenger'];
        self::assertSame($before['failed'] + 1, $after['failed']);
        self::assertSame($before['pending'] + 1, $after['pending']);
        self::assertTrue($after['ok'], 'a failed message does not make the platform unhealthy');
        self::assertTrue($after['warning']);
    }

    // ------------------------------------------------------------------

    private ?string $suffix = null;

    private function suffix(): string
    {
        return $this->suffix ??= bin2hex(random_bytes(4));
    }

    private function seed(): void
    {
        $db = $this->db();
        $now = new \DateTimeImmutable();
        $ts = fn (string $modify = 'now') => $now->modify($modify)->format('Y-m-d H:i:s');
        $suffix = $this->suffix();

        $this->orgId = $this->insert('organization', [
            'name' => 'Organizatie Test Sanatate ' . $suffix,
            'slug' => 'health-test-' . $suffix,
            'plan' => 'free',
            'max_users' => 1,
            'max_companies' => 2,
            'cancel_at_period_end' => 0,
            'early_adopter_discount' => 0,
            'is_active' => 1,
            'settings' => '[]',
            'created_at' => $ts(),
        ]);

        $userId = $this->insert('user', [
            'email' => 'health-owner-' . $suffix . '@example.test',
            'locale' => 'ro',
            'timezone' => 'Europe/Bucharest',
            'roles' => '[]',
            'created_at' => $ts(),
            'active' => 1,
            'email_verified' => 1,
            'production' => 0,
        ]);

        $this->insert('organization_membership', [
            'user_id' => $userId,
            'organization_id' => $this->orgId,
            'role' => 'owner',
            'permissions' => '[]',
            'is_active' => 1,
            'joined_at' => $ts(),
        ]);

        $this->problemCif = random_int(900000000, 999999999);

        // Shared token, expired: the problem company has nothing else to use.
        $this->insert('anaf_token', [
            'user_id' => $userId,
            'token' => 'placeholder-token',
            'expire_at' => $ts('-1 day'),
            'created_at' => $ts('-100 days'),
            'validated_cifs' => json_encode([$this->problemCif]),
            'exclusive' => 0,
        ]);
        $boundTokenId = $this->insert('anaf_token', [
            'user_id' => $userId,
            'token' => 'placeholder-bound-token',
            'expire_at' => $ts('+60 days'),
            'created_at' => $ts(),
            'exclusive' => 1,
        ]);

        $companyDefaults = [
            'organization_id' => $this->orgId,
            'vat_payer' => 0,
            'city' => 'Oras Test',
            'state' => 'Judet Test',
            'country' => 'RO',
            'vat_on_collection' => 0,
            'oss' => 0,
            'default_currency' => 'RON',
            'archive_enabled' => 0,
            'sync_days_back' => 60,
            'is_read_only' => 0,
            'created_at' => $ts('-10 days'),
        ];

        $this->problemCompanyId = $this->insert('company', $companyDefaults + [
            'name' => 'Firma Problema ' . $suffix,
            'cif' => $this->problemCif,
            'sync_enabled' => 1,
            'last_synced_at' => $ts('-5 days'),
            'spv_access_error' => 'Acces SPV refuzat (test)',
            'spv_access_error_at' => $ts('-1 hour'),
        ]);

        $this->healthyCompanyId = $this->insert('company', $companyDefaults + [
            'name' => 'Firma Sanatoasa ' . $suffix,
            'cif' => $this->problemCif - 1,
            'sync_enabled' => 1,
            'last_synced_at' => $ts('-1 hour'),
            'anaf_token_id' => $boundTokenId,
            'anaf_token_exclusive' => 1,
        ]);

        $documentTotals = ['subtotal' => '100.00', 'vat_total' => '0.00', 'total' => '100.00', 'discount' => '0.00', 'currency' => 'RON'];

        $invoiceId = $this->insert('invoice', $documentTotals + [
            'company_id' => $this->problemCompanyId,
            'document_type' => 'invoice',
            'status' => 'rejected',
            'direction' => 'outgoing',
            'number' => 'FT-HEALTH-1',
            'issue_date' => $now->format('Y-m-d'),
            'language' => 'ro',
            'anaf_status' => 'validation_failed',
            'anaf_error_message' => 'Eroare validare factura (test)',
            'created_at' => $ts('-2 days'),
            'updated_at' => $ts('-1 day'),
        ]);

        $this->insert('einvoice_submission', [
            'invoice_id' => $invoiceId,
            'provider' => 'anaf',
            'status' => 'error',
            'error_message' => 'Eroare incarcare (test)',
            'created_at' => $ts('-1 day'),
            'updated_at' => $ts('-1 day'),
        ]);

        $this->insert('delivery_note', $documentTotals + [
            'company_id' => $this->problemCompanyId,
            'number' => 'AV-HEALTH-1',
            'status' => 'issued',
            'issue_date' => $now->format('Y-m-d'),
            'etransport_status' => 'nok',
            'etransport_error_message' => 'Aviz respins (test)',
            'created_at' => $ts('-1 day'),
            'updated_at' => $ts('-1 day'),
        ]);

        $this->insert('tax_declaration', [
            'company_id' => $this->problemCompanyId,
            'type' => 'd300',
            'status' => 'error',
            'year' => 2026,
            'month' => 10,
            'period_type' => 'monthly',
            'error_message' => 'Declaratie respinsa (test)',
            'created_at' => $ts('-1 day'),
            'updated_at' => $ts('-1 day'),
        ]);

        $endpointId = $this->insert('webhook_endpoint', [
            'company_id' => $this->problemCompanyId,
            'url' => 'https://hooks.example.test/storno?secret=placeholder',
            'events' => '["invoice.created"]',
            'secret' => 'placeholder-secret',
            'is_active' => 1,
            'created_at' => $ts(),
        ]);
        $this->insert('webhook_delivery', [
            'endpoint_id' => $endpointId,
            'event_type' => 'invoice.created',
            'payload' => '{}',
            'attempt' => 3,
            'status' => 'failed',
            'error_message' => 'Connection refused (test)',
            'triggered_at' => $ts('-1 hour'),
        ]);

        $this->insert('import_job', [
            'company_id' => $this->problemCompanyId,
            'created_by_id' => $userId,
            'import_type' => 'clients',
            'source' => 'generic',
            'file_format' => 'csv',
            'status' => 'failed',
            'total_rows' => 10,
            'created_count' => 0,
            'updated_count' => 0,
            'skipped_count' => 0,
            'error_count' => 1,
            'errors' => json_encode([['row' => 3, 'field' => 'cif', 'message' => 'CIF invalid (test)']]),
            'created_at' => $ts('-1 hour'),
            'updated_at' => $ts('-1 hour'),
        ]);

        $this->insert('backup_job', [
            'company_id' => $this->problemCompanyId,
            'initiated_by_id' => $userId,
            'type' => 'backup',
            'status' => 'failed',
            'progress' => 40,
            'error_message' => 'Disk full (test)',
            'created_at' => $ts('-1 hour'),
            'updated_at' => $ts('-1 hour'),
        ]);

        $this->insert('notification', [
            'user_id' => $userId,
            'type' => 'test.health',
            'channel' => 'push',
            'title' => 'Titlu test',
            'message' => 'Mesaj test',
            'sent_at' => $ts('-1 hour'),
            'is_read' => 0,
            'data' => json_encode(['companyId' => $this->problemCompanyId]),
            'email_sent' => 0,
            'push_attempted' => 1,
            'push_error' => 'Device token expired (test)',
            'created_at' => $ts('-1 hour'),
        ]);

        $this->insertFailedMessage();
    }

    private function insertFailedMessage(): void
    {
        $envelope = (new Envelope(new ValidateViesMessage('00000000-0000-7000-8000-000000000001')))
            ->with(new RedeliveryStamp(1), new RedeliveryStamp(2), new RedeliveryStamp(3))
            ->with(new SentToFailureTransportStamp('async'))
            ->with(ErrorDetailsStamp::create(new \RuntimeException('Serviciu indisponibil "test"; cod 7')));

        $encoded = (new PhpSerializer())->encode($envelope);
        $this->messageIds[] = $this->insertMessage('failed', '[]', $encoded['body']);
    }

    private function insertMessage(string $queue, string $headers, string $body): int
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->db()->insert('messenger_messages', [
            'body' => $body,
            'headers' => $headers,
            'queue_name' => $queue,
            'created_at' => $now,
            'available_at' => $now,
        ]);

        return (int) $this->db()->lastInsertId();
    }

    private function insert(string $table, array $row): string
    {
        $id = Uuid::v7()->toRfc4122();
        $quoted = [];
        foreach (['id' => $id] + $row as $column => $value) {
            $quoted['`' . $column . '`'] = $value;
        }
        $this->db()->insert('`' . $table . '`', $quoted);
        $this->created[] = [$table, $id];

        return $id;
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }
}
