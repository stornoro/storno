<?php

namespace App\Tests\Unit;

use App\Message\DeleteCompanyDataMessage;
use App\Message\GenerateBackupMessage;
use App\Message\RestoreBackupMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Routing is declared only under when@prod, so the test env runs every message inline and no
 * functional test notices a message that prod would also run inside the HTTP request. Jobs
 * that can outlast the 60 s request limit must go to the worker.
 */
class MessengerRoutingTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function workerMessages(): iterable
    {
        yield 'backup' => [GenerateBackupMessage::class];
        yield 'restore' => [RestoreBackupMessage::class];
        yield 'company deletion' => [DeleteCompanyDataMessage::class];
    }

    #[DataProvider('workerMessages')]
    public function testProdRoutesTheMessageToTheAsyncWorker(string $message): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2) . '/config/packages/messenger.yaml');
        $routing = $config['when@prod']['framework']['messenger']['routing'] ?? [];

        self::assertSame('async', $routing[$message] ?? null, "$message runs inside the HTTP request in prod");
    }
}
