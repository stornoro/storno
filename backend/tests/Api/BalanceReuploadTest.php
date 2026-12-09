<?php

namespace App\Tests\Api;

use App\Service\Balance\TrialBalanceParsedResult;
use App\Service\Balance\TrialBalancePdfParser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class BalanceReuploadTest extends ApiTestCase
{
    private const YEAR = 2031;
    private const MONTH = 7;

    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /**
     * A deleted balance kept the one-per-month unique key, so uploading that month again
     * crashed with a 500.
     */
    public function testAMonthCanBeUploadedAgainAfterItsBalanceWasDeleted(): void
    {
        $this->login();
        $companyId = $this->getFirstCompanyId();

        $this->withReplacedServices([TrialBalancePdfParser::class => $this->parserForTheTestMonth()], function () use ($companyId) {
            $first = $this->upload($companyId, 'first');
            $this->assertResponseStatusCodeSame(201);
            $this->assertTrue($first['results'][0]['success'], json_encode($first));
            $firstId = $first['results'][0]['id'];

            $this->apiDelete('/api/v1/balances/' . $firstId, ['X-Company' => $companyId]);
            $this->assertResponseStatusCodeSame(204);

            $second = $this->upload($companyId, 'second');
            $this->assertResponseStatusCodeSame(201);
            $this->assertTrue($second['results'][0]['success'], json_encode($second));
            $this->assertNotSame($firstId, $second['results'][0]['id']);
            $this->assertSame(self::YEAR, $second['results'][0]['year']);
            $this->assertSame(self::MONTH, $second['results'][0]['month']);

            // The deleted balance is gone for good, the new one is the only one of the month
            $connection = static::getContainer()->get('doctrine')->getConnection();
            $rows = $connection->fetchAllAssociative(
                'SELECT id, deleted_at FROM trial_balance WHERE company_id = ? AND year = ? AND month = ?',
                [$companyId, self::YEAR, self::MONTH],
            );
            $this->assertCount(1, $rows);
            $this->assertSame($second['results'][0]['id'], $rows[0]['id']);
            $this->assertNull($rows[0]['deleted_at']);

            $this->apiDelete('/api/v1/balances/' . $second['results'][0]['id'], ['X-Company' => $companyId]);
        });
    }

    private function parserForTheTestMonth(): TrialBalancePdfParser
    {
        $parsed = new TrialBalanceParsedResult();
        $parsed->year = self::YEAR;
        $parsed->month = self::MONTH;

        $parser = $this->createMock(TrialBalancePdfParser::class);
        $parser->method('parse')->willReturn($parsed);

        return $parser;
    }

    private function upload(string $companyId, string $marker): array
    {
        $path = tempnam(sys_get_temp_dir(), 'balance') . '.pdf';
        // Enough of a PDF for the content type check; the parser is replaced
        file_put_contents($path, "%PDF-1.4\n% {$marker} " . uniqid('', true) . "\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $this->tempFiles[] = $path;

        $headers = $this->buildHeaders(['X-Company' => $companyId]);
        unset($headers['CONTENT_TYPE']);
        $this->client->request('POST', '/api/v1/balances/upload', [], [
            'file' => new UploadedFile($path, "balanta-{$marker}.pdf", 'application/pdf', null, true),
        ], $headers);

        return $this->decodeResponse();
    }
}
