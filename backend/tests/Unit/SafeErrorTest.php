<?php

namespace App\Tests\Unit;

use App\Http\SafeError;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;

class SafeErrorTest extends TestCase
{
    public function testMessagesWrittenForTheUserPassThrough(): void
    {
        $this->assertSame('Factura este deja emisa.', SafeError::message(new \DomainException('Factura este deja emisa.')));
        $this->assertSame('ANAF: CIF invalid', SafeError::message(new \RuntimeException('ANAF: CIF invalid')));
        $this->assertSame('Bad input', SafeError::message(new \InvalidArgumentException('Bad input')));
    }

    public function testInfrastructureErrorsAreReplaced(): void
    {
        $leaky = [
            new \PDOException('SQLSTATE[42S22]: Column not found: 1054 Unknown column t0.token_version'),
            new \TypeError('App\\Service\\Foo::bar(): Argument #1 must be of type string, null given, called in /app/src/Foo.php'),
            new \ErrorException('file_get_contents(/app/var/secret): Failed to open stream'),
            new TransportException('Could not resolve host: redis'),
            new ConnectionException(new \Doctrine\DBAL\Driver\PDO\Exception('SQLSTATE[HY000] [2002] db:3306'), null),
        ];

        foreach ($leaky as $e) {
            $this->assertSame(SafeError::GENERIC, SafeError::message($e), $e::class);
        }
        $this->assertSame('Export failed.', SafeError::message(new \PDOException('SQLSTATE'), 'Export failed.'));
    }

    public function testTheHiddenErrorIsLogged(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };
        SafeError::setLogger(static fn () => $logger);

        SafeError::message(new \PDOException('SQLSTATE[HY000] secret detail'));
        SafeError::message(new \DomainException('shown to the user'));
        SafeError::setLogger(static fn () => null);

        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('secret detail', $logger->records[0][1]);
    }
}
