<?php

namespace App\Tests\Api;

use App\Service\Declaration\DeclarationFilingQueue;

/**
 * API and MCP submissions wait in a queue for the local agent, the only one holding the
 * certificate ANAF asks for; an ANAF server error puts the declaration back with a pause.
 */
class DeclarationFilingQueueTest extends ApiTestCase
{
    public function testSubmitQueuesForTheAgentAndServerErrorsAreRetried(): void
    {
        $this->login();
        $h = ['X-Company' => $this->getFirstCompanyId()];
        $decl = $this->apiPost('/api/v1/declarations', ['type' => 'd300', 'year' => 2025, 'month' => 3], $h);
        $this->assertResponseStatusCodeSame(201);
        $id = $decl['id'];

        $submitted = $this->apiPost('/api/v1/declarations/' . $id . '/submit', [], $h);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('queued', $submitted['status']);
        $this->assertTrue($submitted['filing']['queued']);
        $this->assertArrayHasKey('agentListening', $submitted['filing']);

        $queue = $this->apiGet('/api/v1/declarations/agent-queue', $h);
        $this->assertResponseStatusCodeSame(200);
        $this->assertContains($id, array_column($queue['declarations'], 'id'));

        // the agent polled, so the next submit reports someone listening
        $this->apiPost('/api/v1/declarations/' . $id . '/submit', [], $h);
        $this->assertResponseStatusCodeSame(400, 'already queued');

        // ANAF answers with a technical error: back in the queue, not due before the pause
        $after = $this->apiPost('/api/v1/declarations/' . $id . '/agent-result', ['statusCode' => 200, 'body' => 'Ne cerem scuze. Motivul: <span>Eroare tehnica bd01</span>'], $h);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('queued', $after['status']);
        $this->assertSame(1, $after['submitAttempts']);
        $this->assertNotNull($after['nextAttemptAt']);
        $this->assertStringContainsString('bd01', $after['errorMessage']);
        $this->assertStringContainsString('1 din 8', $after['errorMessage']);
        $this->assertNotContains($id, array_column($this->apiGet('/api/v1/declarations/agent-queue', $h)['declarations'], 'id'));

        // every retry fails: after the 8th it stops in error
        for ($i = 2; $i <= count(DeclarationFilingQueue::RETRY_DELAYS_MINUTES) + 1; $i++) {
            $after = $this->apiPost('/api/v1/declarations/' . $id . '/agent-result', ['error' => 'curl: (28) Operation timed out'], $h);
        }
        $this->assertSame('error', $after['status']);
        $this->assertNull($after['nextAttemptAt']);
        $this->assertStringContainsString('8 ori', $after['errorMessage']);

        // the company's users are told, even though ANAF's reason is longer than a notification line
        $notified = static::getContainer()->get('doctrine')->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE type = 'declaration.retry_exhausted' AND data LIKE ?",
            ['%' . $id . '%'],
        );
        $this->assertGreaterThan(0, (int) $notified);

        // a failed declaration can be queued again by hand
        $again = $this->apiPost('/api/v1/declarations/' . $id . '/submit', [], $h);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('queued', $again['status']);
        $this->assertSame(0, $again['submitAttempts']);

        // a refusal is final
        $refused = $this->apiPost('/api/v1/declarations/' . $id . '/agent-result', ['statusCode' => 200, 'body' => 'Motivul: <span>CUI-ul nu corespunde semnatarului</span>'], $h);
        $this->assertSame('error', $refused['status']);
        $this->assertNull($refused['nextAttemptAt']);

        $this->apiDelete('/api/v1/declarations/' . $id, $h);
    }
}
