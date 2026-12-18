<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * Signing from another device through the agent: who may ask, the deadline, one
 * use per request, and what is left in storage and in the database afterwards.
 */
class RemoteSigningTest extends ApiTestCase
{
    private const CERT = 'aa11bb22cc33';

    /** @var array<string, mixed>|null */
    private ?array $orgBefore = null;
    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        // Every test but the plan one runs on a paid plan, whatever the fixtures say.
        $this->setPlan('business');
        // The test database outlives a test: requests an earlier test left open would count against the per-user limit.
        $this->db()->executeStatement("UPDATE remote_sign_request SET state = 'cancelled', sealed = NULL WHERE state IN ('pending', 'claimed')");
    }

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
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testListReportsThePlanAndTheLimits(): void
    {
        $data = $this->apiGet('/api/v1/remote-signing/agents');

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['available']);
        $this->assertSame(180, $data['ttlSeconds']);
        $this->assertSame(20 * 1024 * 1024, $data['maxTotalBytes']);
        $this->assertIsArray($data['data']);
    }

    public function testFreePlanIsRefusedEverywhereItCosts(): void
    {
        $this->setPlan('freemium');

        $list = $this->apiGet('/api/v1/remote-signing/agents');
        $this->assertResponseIsSuccessful();
        $this->assertFalse($list['available']);

        $this->apiPost('/api/v1/remote-signing/agents', ['publicKey' => base64_encode(random_bytes(32)), 'platform' => 'darwin', 'name' => 'Mac']);
        $this->assertResponseStatusCodeSame(402);

        $this->postRequest(Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122(), [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(402);
    }

    public function testAnAgentOfALapsedPlanIsRefused(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->setPlan('freemium');

        $this->agentCall('POST', '/heartbeat', $key, ['agentId' => $agentId]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testRegisterValidatesTheKeyAndRefusesApiKeys(): void
    {
        $this->apiPost('/api/v1/remote-signing/agents', ['publicKey' => 'not-a-key', 'platform' => 'darwin']);
        $this->assertResponseStatusCodeSame(422);

        $this->apiPost('/api/v1/remote-signing/agents', ['publicKey' => base64_encode(random_bytes(32)), 'platform' => 'amiga']);
        $this->assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/api/v1/remote-signing/agents', [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->ordinaryApiKey(),
        ], json_encode(['publicKey' => base64_encode(random_bytes(32)), 'platform' => 'darwin']));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testRegisteringTheSameComputerAgainReplacesItsKey(): void
    {
        $publicKey = base64_encode(random_bytes(32));
        [$agentId, $firstKey] = $this->registerAgent($publicKey);
        [$again, $secondKey] = $this->registerAgent($publicKey);

        $this->assertSame($agentId, $again);
        $this->assertNotSame($firstKey, $secondKey);

        $this->agentCall('POST', '/heartbeat', $firstKey, ['agentId' => $agentId]);
        $this->assertResponseStatusCodeSame(403);
        $this->agentCall('POST', '/heartbeat', $secondKey, ['agentId' => $agentId]);
        $this->assertResponseIsSuccessful();
    }

    public function testTheAgentKeyOpensNothingElse(): void
    {
        $companyId = $this->getFirstCompanyId();
        [, $key] = $this->registerAgent();

        // A route guarded by a permission: the agent scope is not one.
        $this->client->request('GET', '/api/v1/spv/documents', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $key, 'HTTP_X_COMPANY' => $companyId]);
        $this->assertResponseStatusCodeSame(403);

        // The devices' side of remote signing refuses every API key, this one included.
        $this->client->request('GET', '/api/v1/remote-signing/agents', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $key]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnApiKeyReadsTheStateButCannotAct(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $created = $this->apiPost('/api/v1/api-tokens', ['name' => 'Remote signing reader', 'scopes' => ['settings.view']]);
        $headers = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $created['token']];

        $this->client->request('GET', '/api/v1/remote-signing/agents', [], [], $headers);
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/api/v1/remote-signing/requests', [], [], $headers);
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/api/v1/remote-signing/requests', [
            'id' => Uuid::v4()->toRfc4122(), 'agentId' => $agentId, 'certificateId' => self::CERT, 'sealed' => base64_encode(random_bytes(160)),
        ], ['files' => [$this->pdf('a')]], $headers);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('DELETE', "/api/v1/remote-signing/agents/$agentId", [], [], $headers);
        $this->assertResponseStatusCodeSame(403);

        // A key without the permission reads nothing.
        $this->client->request('GET', '/api/v1/remote-signing/agents', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->ordinaryApiKey()]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAStripeAppTokenCannotActEither(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $companyId = $this->getFirstCompanyId();

        $session = $this->token;
        $this->token = null;
        $device = $this->apiPost('/api/v1/stripe-app/oauth/device', ['stripe_account_id' => 'acct_test_remote_sign_0001']);
        $this->token = $session;
        $this->apiPost('/api/v1/stripe-app/oauth/approve', ['user_code' => $device['user_code'], 'company_id' => $companyId, 'approve' => true]);
        $this->assertResponseStatusCodeSame(200);
        sleep(2);
        $this->token = null;
        $tokens = $this->apiPost('/api/v1/stripe-app/token', ['grant_type' => 'device_code', 'device_code' => $device['device_code'], 'stripe_account_id' => 'acct_test_remote_sign_0001']);
        $this->assertResponseStatusCodeSame(200);
        $headers = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STRIPE_APP_TOKEN' => $tokens['access_token']];

        $this->client->request('POST', '/api/v1/remote-signing/agents', [], [], $headers + ['CONTENT_TYPE' => 'application/json'], json_encode(['publicKey' => base64_encode(random_bytes(32)), 'platform' => 'darwin']));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/api/v1/remote-signing/requests', [
            'id' => Uuid::v4()->toRfc4122(), 'agentId' => $agentId, 'certificateId' => self::CERT, 'sealed' => base64_encode(random_bytes(160)),
        ], ['files' => [$this->pdf('a')]], $headers);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('DELETE', "/api/v1/remote-signing/agents/$agentId", [], [], $headers);
        $this->assertResponseStatusCodeSame(403);
        // The same rule now keeps such a token away from creating API keys.
        $this->client->request('POST', '/api/v1/api-tokens', [], [], $headers + ['CONTENT_TYPE' => 'application/json'], json_encode(['name' => 'x', 'scopes' => ['invoice.view']]));
        $this->assertResponseStatusCodeSame(403);
        $this->token = $session;
    }

    public function testNothingIsAcceptedLongAfterTheDeadline(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $docId = $this->postRequest($id, $agentId, [$this->pdf('a')])['documents'][0]['id'];
        $this->assertResponseStatusCodeSame(201);
        $this->heartbeat($agentId, $key);
        $this->db()->update('remote_sign_request', ['expires_at' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')], ['id' => $id]);

        $this->agentCall('GET', "/requests/$id/documents/$docId", $key);
        $this->assertResponseStatusCodeSame(409);
        $this->agentCall('POST', "/requests/$id/documents/$docId/signed", $key, $this->pdfBytes('a') . '%signed', 'application/pdf');
        $this->assertResponseStatusCodeSame(409);
        $this->agentCall('POST', "/requests/$id/result", $key, ['state' => 'signed', 'documents' => [['id' => $docId, 'outcome' => 'signed']]]);
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('failed', $this->apiGet("/api/v1/remote-signing/requests/$id")['state']);
    }

    public function testAFailedRequestKeepsNoSignedCopy(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $created = $this->postRequest($id, $agentId, [$this->pdf('a'), $this->pdf('b')]);
        $this->assertResponseStatusCodeSame(201);
        [$first, $second] = [$created['documents'][0]['id'], $created['documents'][1]['id']];
        $this->heartbeat($agentId, $key);
        $this->agentCall('POST', "/requests/$id/documents/$first/signed", $key, $this->pdfBytes('a') . '%signed', 'application/pdf');
        $this->assertResponseStatusCodeSame(201);

        $this->agentCall('POST', "/requests/$id/result", $key, ['state' => 'failed', 'failure' => 'upload', 'documents' => [['id' => $first, 'outcome' => 'signed'], ['id' => $second, 'outcome' => 'failed']]]);

        $status = $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertSame('failed', $status['state']);
        $this->assertFalse($status['documents'][0]['signed']);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM remote_sign_document WHERE request_id = ? AND (signed_path IS NOT NULL OR input_path IS NOT NULL)', [$id]));
    }

    public function testFilesTogetherHaveALimit(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        // The test browser applies PHP's own upload limit to each file, as the web server would.
        if (\Symfony\Component\HttpFoundation\File\UploadedFile::getMaxFilesize() < 12 * 1024 * 1024) {
            $this->markTestSkipped('upload_max_filesize is below the 11 MB files this test sends.');
        }
        $big = "%PDF-1.7\n" . str_repeat('a', 11 * 1024 * 1024);

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->file('a.pdf', $big), $this->file('b.pdf', $big)]);

        $this->assertResponseStatusCodeSame(413);
        $this->assertSame('TOTAL_TOO_LARGE', $this->decodeResponse()['code']);
    }

    public function testTheAgentIsToldWhyItIsRefused(): void
    {
        [$agentId, $key] = $this->registerAgent();
        [$otherId] = $this->registerAgent();

        $this->assertSame('AGENT_UNKNOWN', $this->agentCall('POST', '/heartbeat', $key, ['agentId' => $otherId])['code']);
        $this->assertSame('AGENT_KEY', $this->agentCall('POST', '/heartbeat', $this->ordinaryApiKey(), [])['code']);
        $this->setPlan('freemium');
        $this->assertSame('PLAN_LIMIT', $this->agentCall('POST', '/heartbeat', $key, ['agentId' => $agentId])['code']);
    }

    public function testAnOrdinaryApiKeyCannotActAsAnAgent(): void
    {
        $this->agentCall('POST', '/heartbeat', $this->ordinaryApiKey(), []);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/api/v1/remote-signing/agent/heartbeat', [], [], $this->buildHeaders(), '{}');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testARequestNeedsAnAgentThatIsOnlineUnlockedAndHoldsTheCertificate(): void
    {
        [$agentId, $key] = $this->registerAgent();

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('AGENT_OFFLINE', $this->decodeResponse()['code']);

        $this->heartbeat($agentId, $key);
        $list = $this->apiGet('/api/v1/remote-signing/agents');
        $mine = array_values(array_filter($list['data'], static fn (array $a) => $a['id'] === $agentId))[0];
        $this->assertTrue($mine['online']);
        $this->assertTrue($mine['tokenPresent']);
        $this->assertSame(self::CERT, $mine['certificates'][0]['id']);

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('a')], ['certificateId' => 'ffff']);
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('CERTIFICATE_UNAVAILABLE', $this->decodeResponse()['code']);

        $this->heartbeat($agentId, $key, ['locked' => true]);
        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('AGENT_LOCKED', $this->decodeResponse()['code']);
    }

    public function testARequestIsValidated(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);

        $this->postRequest('not-a-uuid', $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(422);

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('a')], ['sealed' => base64_encode('short')]);
        $this->assertResponseStatusCodeSame(422);

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, []);
        $this->assertResponseStatusCodeSame(422);

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->file('notes.pdf', 'plain text, not a PDF')]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('FILE_TYPE', $this->decodeResponse()['code']);

        $this->postRequest(Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122(), [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM remote_sign_request WHERE agent_id = ?', [$agentId]));
    }

    public function testNamesSentApartReplaceTheMultipartFileNames(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);

        $created = $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [
            $this->file('Anexa%201.pdf', $this->pdfBytes('one')),
            $this->file('kept.pdf', $this->pdfBytes('two')),
            $this->file('third.pdf', $this->pdfBytes('three')),
        ], ['names' => ['Anexa 1.pdf', '', '../../etc/Contract ș.pdf']]);
        $this->assertResponseStatusCodeSame(201);

        $this->assertSame(['Anexa 1.pdf', 'kept.pdf', 'Contract ș.pdf'], array_column($created['documents'], 'name'));
    }

    public function testSignedFlowHandsTheRequestOverOnceAndCleansUp(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);

        $id = Uuid::v4()->toRfc4122();
        $input = $this->pdfBytes('contract');
        $created = $this->postRequest($id, $agentId, [$this->file('contract.pdf', $input)], ['placement' => json_encode(['page' => 1, 'x' => 0.5, 'y' => 0.8])]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('pending', $created['state']);
        $this->assertSame(hash('sha256', $input), $created['documents'][0]['sha256']);
        $this->assertArrayNotHasKey('sealed', $created);
        $docId = $created['documents'][0]['id'];

        // The same id cannot be used for a second request.
        $this->postRequest($id, $agentId, [$this->pdf('other')]);
        $this->assertResponseStatusCodeSame(409);

        $claimed = $this->heartbeat($agentId, $key)['request'];
        $this->assertSame($id, $claimed['id']);
        $this->assertSame(self::CERT, $claimed['certificateId']);
        $this->assertNotEmpty($claimed['sealed']);
        // MySQL stores a JSON object with its keys in its own order.
        $this->assertEquals(['page' => 1, 'x' => 0.5, 'y' => 0.8], $claimed['placement']);
        $this->assertSame(hash('sha256', $input), $claimed['documents'][0]['sha256']);
        $this->assertSame('contract.pdf', $claimed['documents'][0]['name']);

        // Handed over once.
        $this->assertNull($this->heartbeat($agentId, $key)['request']);
        $this->assertSame('claimed', $this->apiGet("/api/v1/remote-signing/requests/$id")['state']);

        $this->agentCall('GET', "/requests/$id/documents/$docId", $key);
        $this->assertResponseIsSuccessful();
        $this->assertSame($input, $this->client->getResponse()->getContent());

        // Nothing to download before the agent reports.
        $this->apiGet("/api/v1/remote-signing/requests/$id/documents/$docId/download");
        $this->assertResponseStatusCodeSame(404);

        $signed = $input . "\n%signed";
        $this->agentCall('POST', "/requests/$id/documents/$docId/signed", $key, $signed, 'application/pdf');
        $this->assertResponseStatusCodeSame(201);
        $this->agentCall('POST', "/requests/$id/documents/$docId/signed", $key, $signed, 'application/pdf');
        $this->assertResponseStatusCodeSame(409);

        $this->agentCall('POST', "/requests/$id/result", $key, ['state' => 'signed', 'documents' => [['id' => $docId, 'outcome' => 'signed']]]);
        $this->assertResponseIsSuccessful();

        $status = $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertSame('signed', $status['state']);
        $this->assertTrue($status['documents'][0]['signed']);
        $this->assertSame('contract-semnat.pdf', $status['documents'][0]['signedName']);
        $this->assertSame(hash('sha256', $signed), $status['documents'][0]['signedSha256']);

        $this->client->request('GET', "/api/v1/remote-signing/requests/$id/documents/$docId/download", [], [], $this->buildHeaders());
        $this->assertResponseIsSuccessful();
        $this->assertSame($signed, $this->client->getResponse()->getContent());

        $row = $this->db()->fetchAssociative('SELECT sealed FROM remote_sign_request WHERE id = ?', [$id]);
        $this->assertNull($row['sealed'], 'the PIN envelope must not outlive the request');
        $this->assertNull($this->db()->fetchOne('SELECT input_path FROM remote_sign_document WHERE id = ?', [$docId]));

        // The agent can no longer read or write anything of a closed request.
        $this->agentCall('GET', "/requests/$id/documents/$docId", $key);
        $this->assertResponseStatusCodeSame(409);
        $this->agentCall('POST', "/requests/$id/result", $key, ['state' => 'failed', 'failure' => 'signing', 'documents' => []]);
        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('signed', $this->apiGet("/api/v1/remote-signing/requests/$id")['state']);

        $audit = $this->db()->fetchAssociative("SELECT action, changes FROM audit_log WHERE entity_type = 'RemoteSignRequest' AND entity_id = ?", [$id]);
        $this->assertSame('remote_sign.signed', $audit['action']);
        $this->assertStringContainsString(hash('sha256', $input), $audit['changes']);
    }

    public function testSignedWithoutTheFileCountsAsFailed(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $docId = $this->postRequest($id, $agentId, [$this->pdf('a')])['documents'][0]['id'];
        $this->heartbeat($agentId, $key);

        $this->agentCall('POST', "/requests/$id/result", $key, ['state' => 'signed', 'documents' => [['id' => $docId, 'outcome' => 'signed']]]);

        $status = $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertSame('failed', $status['state']);
        $this->assertSame('failed', $status['documents'][0]['outcome']);
    }

    public function testWrongPinFailsTheRequestDropsTheFilesAndLocksTheAgent(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $created = $this->postRequest($id, $agentId, [$this->pdf('a'), $this->pdf('b')]);
        [$first, $second] = [$created['documents'][0]['id'], $created['documents'][1]['id']];
        $this->heartbeat($agentId, $key);

        $this->agentCall('POST', "/requests/$id/result", $key, [
            'state' => 'failed', 'failure' => 'wrong-pin', 'message' => 'PIN greșit.', 'locked' => true,
            'documents' => [['id' => $first, 'outcome' => 'failed', 'message' => 'PIN greșit.'], ['id' => $second, 'outcome' => 'skipped']],
        ]);
        $this->assertResponseIsSuccessful();

        $status = $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertSame('failed', $status['state']);
        $this->assertSame('wrong-pin', $status['failure']);
        $this->assertSame('skipped', $status['documents'][1]['outcome']);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM remote_sign_document WHERE request_id = ? AND input_path IS NOT NULL', [$id]));

        $list = $this->apiGet('/api/v1/remote-signing/agents');
        $mine = array_values(array_filter($list['data'], static fn (array $a) => $a['id'] === $agentId))[0];
        $this->assertTrue($mine['locked']);

        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('c')]);
        $this->assertSame('AGENT_LOCKED', $this->decodeResponse()['code']);
    }

    public function testARequestNobodyTookExpiresAndIsNeverHandedOver(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $docId = $this->postRequest($id, $agentId, [$this->pdf('a')])['documents'][0]['id'];
        $this->db()->update('remote_sign_request', ['expires_at' => (new \DateTimeImmutable('-5 seconds'))->format('Y-m-d H:i:s')], ['id' => $id]);

        $this->assertNull($this->heartbeat($agentId, $key)['request']);

        $status = $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertSame('expired', $status['state']);
        $this->assertNull($this->db()->fetchOne('SELECT sealed FROM remote_sign_request WHERE id = ?', [$id]));
        $this->agentCall('GET', "/requests/$id/documents/$docId", $key);
        $this->assertResponseStatusCodeSame(409);
    }

    public function testAClaimedRequestTheAgentNeverReportedOnIsClosed(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $this->postRequest($id, $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(201);
        $this->heartbeat($agentId, $key);

        // Past the deadline but inside the grace period: the agent may still be signing.
        $this->db()->update('remote_sign_request', ['expires_at' => (new \DateTimeImmutable('-30 seconds'))->format('Y-m-d H:i:s')], ['id' => $id]);
        $this->assertSame('claimed', $this->apiGet("/api/v1/remote-signing/requests/$id")['state']);

        $this->db()->update('remote_sign_request', ['expires_at' => (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s')], ['id' => $id]);
        $status = $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertSame('failed', $status['state']);
        $this->assertSame('agent-silent', $status['failure']);
    }

    public function testCancelWorksOnlyBeforeTheAgentTakesTheRequest(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);

        $first = Uuid::v4()->toRfc4122();
        $this->postRequest($first, $agentId, [$this->pdf('a')]);
        $cancelled = $this->apiPost("/api/v1/remote-signing/requests/$first/cancel");
        $this->assertResponseIsSuccessful();
        $this->assertSame('cancelled', $cancelled['state']);
        $this->assertNull($this->heartbeat($agentId, $key)['request']);

        $second = Uuid::v4()->toRfc4122();
        $this->postRequest($second, $agentId, [$this->pdf('b')]);
        $this->heartbeat($agentId, $key);
        $this->apiPost("/api/v1/remote-signing/requests/$second/cancel");
        $this->assertResponseStatusCodeSame(409);
    }

    public function testOpenRequestsAreLimitedPerUser(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        for ($i = 0; $i < 3; ++$i) {
            $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf("n$i")]);
            $this->assertResponseStatusCodeSame(201);
        }
        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('over')]);
        $this->assertResponseStatusCodeSame(429);
    }

    public function testAnotherUserSeesNeitherTheAgentNorTheRequest(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $this->postRequest($id, $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(201);

        $this->login('user@localhost.com');
        $this->setPlan('business');

        $list = $this->apiGet('/api/v1/remote-signing/agents');
        $this->assertSame([], array_filter($list['data'] ?? [], static fn (array $a) => $a['id'] === $agentId));
        $this->apiGet("/api/v1/remote-signing/requests/$id");
        $this->assertResponseStatusCodeSame(404);
        $this->apiPost("/api/v1/remote-signing/requests/$id/cancel");
        $this->assertResponseStatusCodeSame(404);
        $this->postRequest(Uuid::v4()->toRfc4122(), $agentId, [$this->pdf('b')]);
        $this->assertResponseStatusCodeSame(404);
        $this->apiDelete("/api/v1/remote-signing/agents/$agentId");
        $this->assertResponseStatusCodeSame(404);
    }

    public function testOneAgentCannotTouchAnotherAgentsRequest(): void
    {
        [$agentId, $key] = $this->registerAgent();
        [$otherId, $otherKey] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $this->heartbeat($otherId, $otherKey);
        $id = Uuid::v4()->toRfc4122();
        $docId = $this->postRequest($id, $agentId, [$this->pdf('a')])['documents'][0]['id'];

        $this->assertNull($this->heartbeat($otherId, $otherKey)['request']);
        $this->heartbeat($agentId, $key);

        $this->agentCall('GET', "/requests/$id/documents/$docId", $otherKey);
        $this->assertResponseStatusCodeSame(404);
        $this->agentCall('POST', "/requests/$id/result", $otherKey, ['state' => 'signed', 'documents' => []]);
        $this->assertResponseStatusCodeSame(404);
        $this->agentCall('POST', '/heartbeat', $otherKey, ['agentId' => $agentId]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testRevokingAnAgentCutsItsKeyAndCancelsWhatWaits(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $this->postRequest($id, $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(201);

        $this->apiDelete("/api/v1/remote-signing/agents/$agentId");
        $this->assertResponseStatusCodeSame(204);

        $this->agentCall('POST', '/heartbeat', $key, ['agentId' => $agentId]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('cancelled', $this->apiGet("/api/v1/remote-signing/requests/$id")['state']);
    }

    public function testCleanupPurgesOldRequests(): void
    {
        [$agentId, $key] = $this->registerAgent();
        $this->heartbeat($agentId, $key);
        $id = Uuid::v4()->toRfc4122();
        $this->postRequest($id, $agentId, [$this->pdf('a')]);
        $this->assertResponseStatusCodeSame(201);
        $this->apiPost("/api/v1/remote-signing/requests/$id/cancel");
        $this->db()->update('remote_sign_request', ['created_at' => (new \DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s')], ['id' => $id]);

        $purged = static::getContainer()->get(\App\Service\RemoteSigning\RemoteSigningService::class)->purge();

        $this->assertGreaterThanOrEqual(1, $purged);
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM remote_sign_request WHERE id = ?', [$id]));
        $this->assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM remote_sign_document WHERE request_id = ?', [$id]));
    }

    // ── helpers ─────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} agent id, raw API key */
    private function registerAgent(?string $publicKey = null): array
    {
        $data = $this->apiPost('/api/v1/remote-signing/agents', [
            'publicKey' => $publicKey ?? base64_encode(random_bytes(32)), 'platform' => 'darwin', 'name' => 'Test Mac',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertStringStartsWith('af_', $data['apiKey']);

        return [$data['agent']['id'], $data['apiKey']];
    }

    /** A key as an integrator would hold one. Made here so no fixture key's last-used time moves under another test. */
    private function ordinaryApiKey(): string
    {
        $created = $this->apiPost('/api/v1/api-tokens', ['name' => 'Remote signing test', 'scopes' => ['invoice.view']]);
        $this->assertResponseStatusCodeSame(201);

        return $created['token'];
    }

    private function heartbeat(string $agentId, string $key, array $extra = []): array
    {
        $data = $this->agentCall('POST', '/heartbeat', $key, $extra + [
            'agentId' => $agentId, 'version' => '1.11.0', 'platform' => 'darwin', 'name' => 'Test Mac', 'locked' => false, 'tokenPresent' => true,
            'certificates' => [['id' => self::CERT, 'subject' => 'CN=Test Signer', 'issuer' => 'CN=Test CA', 'notAfter' => '2030-01-01T00:00:00Z', 'kind' => 'token']],
        ]);
        $this->assertResponseIsSuccessful();

        return $data;
    }

    private function agentCall(string $method, string $path, string $key, array|string|null $body = null, string $contentType = 'application/json'): array
    {
        $this->client->request($method, '/api/v1/remote-signing/agent' . $path, [], [], [
            'CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $key,
        ], \is_array($body) ? json_encode($body) : $body);
        $content = (string) $this->client->getResponse()->getContent();

        return str_starts_with($content, '{') ? (json_decode($content, true) ?? []) : [];
    }

    /** @param UploadedFile[] $files */
    private function postRequest(string $id, string $agentId, array $files, array $fields = []): array
    {
        $this->client->request('POST', '/api/v1/remote-signing/requests', $fields + [
            'id' => $id, 'agentId' => $agentId, 'certificateId' => self::CERT, 'sealed' => base64_encode(random_bytes(160)),
        ], ['files' => $files], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);

        return $this->decodeResponse();
    }

    private function pdfBytes(string $seed): string
    {
        return "%PDF-1.7\n% test document $seed\n%%EOF\n";
    }

    private function pdf(string $seed): UploadedFile
    {
        return $this->file("$seed.pdf", $this->pdfBytes($seed));
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'rs');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, 'application/pdf', null, true);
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
