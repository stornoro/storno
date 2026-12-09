<?php

namespace App\Tests\Unit;

use App\DTO\Anaf\ETransportUploadResponse;
use PHPUnit\Framework\TestCase;

class ETransportUploadResponseTest extends TestCase
{
    public function testAcceptedUploadCarriesTheIndexAndNoError(): void
    {
        $r = ETransportUploadResponse::fromResponse(['ExecutionStatus' => 0, 'index_incarcare' => 5001234567, 'UIT' => '0000000000000173']);

        $this->assertTrue($r->success);
        $this->assertSame('5001234567', $r->uploadId);
        $this->assertNull($r->errorMessage);
    }

    public function testErrorsListIsJoined(): void
    {
        $r = ETransportUploadResponse::fromResponse([
            'ExecutionStatus' => 1,
            'Errors' => [
                ['errorMessage' => 'Fisierul transmis nu este valid.'],
                ['errorMessage' => 'CIF-ul nu are drept in SPV.'],
            ],
        ]);

        $this->assertFalse($r->success);
        $this->assertSame("Fisierul transmis nu este valid.\nCIF-ul nu are drept in SPV.", $r->errorMessage);
    }

    public function testFlatErrorKeysAreStillRead(): void
    {
        $this->assertSame('Token invalid', ETransportUploadResponse::fromResponse(['eroare' => 'Token invalid'])->errorMessage);
        $this->assertSame('Unauthorized', ETransportUploadResponse::fromResponse(['error' => 'Unauthorized'])->errorMessage);
        $this->assertSame('Limita depasita', ETransportUploadResponse::fromResponse(['message' => 'Limita depasita'])->errorMessage);
    }

    public function testListOfPlainStringsAndLowercaseKey(): void
    {
        $r = ETransportUploadResponse::fromResponse(['errors' => ['Prima eroare', ['message' => 'A doua']]]);

        $this->assertSame("Prima eroare\nA doua", $r->errorMessage);
    }

    public function testRefusalWithoutAnyTextStillSaysSomething(): void
    {
        foreach ([[], ['ExecutionStatus' => 1], ['Errors' => []], ['eroare' => '  ']] as $payload) {
            $r = ETransportUploadResponse::fromResponse($payload);

            $this->assertFalse($r->success);
            $this->assertNotNull($r->errorMessage);
            $this->assertStringContainsString('ANAF a refuzat notificarea', $r->errorMessage);
        }
    }

    public function testAcceptedUploadCarriesTheUit(): void
    {
        $response = ETransportUploadResponse::fromResponse([
            'ExecutionStatus' => 0,
            'index_incarcare' => 5000000001,
            'UIT' => '1A2B3C4D5E6F7890',
        ]);

        $this->assertTrue($response->success);
        $this->assertSame('5000000001', $response->uploadId);
        $this->assertSame('1A2B3C4D5E6F7890', $response->uit);
    }
}
