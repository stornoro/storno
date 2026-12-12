<?php

namespace App\Tests\Unit;

use App\Service\Declaration\AnafFilingOutcome as O;
use PHPUnit\Framework\TestCase;

/** What the agent brings back from the ANAF portal decides between processing, retry and error. */
class AnafFilingOutcomeTest extends TestCase
{
    public function testIndexMeansUploaded(): void
    {
        $o = O::classify(200, '<p>Documentul a fost depus. Indexul este <b>1222331837</b></p>');
        $this->assertSame(O::UPLOADED, $o->kind);
        $this->assertSame('1222331837', $o->index);
    }

    /** @dataProvider serverErrors */
    public function testAnafServerErrorsAreRetried(?int $status, string $body, ?string $agentError): void
    {
        $this->assertSame(O::TRANSIENT, O::classify($status, $body, $agentError)->kind);
    }

    public static function serverErrors(): iterable
    {
        yield 'bd01 reason' => [200, 'Ne cerem scuze. Motivul: <span class="err">Eroare tehnica bd01</span>', null];
        yield 'unavailable reason' => [200, 'Motivul: Serviciul este momentan indisponibil, incercati mai tarziu', null];
        yield 'http 503' => [503, 'Service Unavailable', null];
        yield 'http 502' => [502, '', null];
        yield 'http 429' => [429, '', null];
        yield 'no answer' => [null, '', null];
        yield 'maintenance page with 200' => [200, '<html><body>Eroare tehnica. Va rugam reveniti.</body></html>', null];
        yield 'agent network error' => [null, '', 'curl: (28) Operation timed out after 60000 milliseconds'];
        yield 'agent connection reset' => [null, '', 'Connection reset by peer'];
    }

    /** @dataProvider refusals */
    public function testRefusalsAreNotRetried(?int $status, string $body, ?string $agentError): void
    {
        $this->assertSame(O::PERMANENT, O::classify($status, $body, $agentError)->kind);
    }

    public static function refusals(): iterable
    {
        yield 'business reason' => [200, 'Ne cerem scuze. Motivul: <span>CUI-ul nu corespunde semnatarului</span>', null];
        yield 'certificate page' => [200, '<form action="/my.policy">Prezentare certificat</form>', null];
        yield 'http 400' => [400, 'Bad Request', null];
        yield 'wrong pin' => [null, '', 'PIN verification failed for certificate 3746'];
    }

    public function testAnUnknownAnswerIsLeftToTheStatusCheck(): void
    {
        $this->assertSame(O::UNKNOWN, O::classify(200, '<html><body>Multumim</body></html>')->kind);
    }
}
