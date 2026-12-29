<?php

namespace App\Tests\Unit;

use App\Service\Backup\CompanyRestoreService;
use App\Service\Cache\CompanyStatsCache;
use App\Service\CompanyDataPurger;
use App\Service\ExchangeRateService;
use App\Service\Insights\InsightsAggregator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A backup ZIP is uploaded by the user. Storage keys found in it must never reach the database:
 * every company without its own bucket shares one, so a restored key could name another
 * company's file.
 */
class CompanyRestoreStoragePathTest extends TestCase
{
    private const TARGET = '0193a000-0000-7000-8000-00000000aaaa';
    private const FOREIGN_PDF = 'invoices/0193a000-0000-7000-8000-00000000bbbb/foreign.pdf';
    private const FOREIGN_ZIP = 'backups/0193a000-0000-7000-8000-00000000bbbb/backup.zip';

    private string $root;
    private Filesystem $storage;
    /** @var list<array{sql: string, params: array}> */
    private array $statements = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/restore_test_' . bin2hex(random_bytes(6));
        mkdir($this->root);
        $this->storage = new Filesystem(new LocalFilesystemAdapter($this->root));
        $this->storage->write(self::FOREIGN_PDF, 'FOREIGN');
        $this->storage->write(self::FOREIGN_ZIP, 'FOREIGN');
        $this->statements = [];
    }

    protected function tearDown(): void
    {
        $this->storage->deleteDirectory('/');
        @rmdir($this->root);
    }

    public function testStorageKeysFromTheArchiveAreDroppedWhenItCarriesNoFiles(): void
    {
        $this->restore($this->archive(includesFiles: false));

        foreach ($this->inserts() as $insert) {
            foreach ($insert['row'] as $column => $value) {
                if (str_ends_with($column, '_path')) {
                    self::assertNull($value, sprintf('%s.%s kept a key from the archive', $insert['table'], $column));
                }
            }
        }
        self::assertCount(4, $this->inserts());
        self::assertSame([], $this->updates());
    }

    public function testFilesInTheArchiveAreStoredUnderTheTargetCompanyOnly(): void
    {
        $this->restore($this->archive(includesFiles: true, files: [
            'files/invoices/inv-old/invoice.pdf' => 'OWN-PDF',
            'files/attachments/att-old/../../../escape.txt' => 'OWN-ATTACHMENT',
        ]));

        $paths = [];
        foreach ($this->updates() as $update) {
            foreach (array_slice($update['params'], 0, -1) as $path) {
                $paths[] = $path;
            }
        }

        self::assertCount(2, $paths);
        foreach ($paths as $path) {
            self::assertStringContainsString('/' . self::TARGET . '/', $path);
            self::assertStringNotContainsString('..', $path);
            self::assertTrue($this->storage->fileExists($path));
        }
        self::assertStringEndsWith('/escape.txt', $paths[1]);
        self::assertSame('FOREIGN', $this->storage->read(self::FOREIGN_PDF));
        self::assertFalse($this->storage->fileExists('escape.txt'));
    }

    private function restore(string $zipContent): void
    {
        $columns = [];
        foreach (['id', 'company_id', 'invoice_id', 'number', 'filename', 'xml_path', 'pdf_path', 'signature_path', 'storage_path', 'etransport_xml_path'] as $name) {
            $columns[] = new Column($name, Type::getType('string'));
        }
        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->method('listTableColumns')->willReturn($columns);

        $conn = $this->createMock(Connection::class);
        $conn->method('createSchemaManager')->willReturn($schema);
        $conn->method('quoteIdentifier')->willReturnCallback(fn (string $id) => '`' . $id . '`');
        $conn->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) {
            $this->statements[] = ['sql' => $sql, 'params' => $params];

            return 1;
        });

        $service = new CompanyRestoreService(
            $this->storage,
            new NullLogger(),
            $this->createMock(CompanyStatsCache::class),
            $this->createMock(CompanyDataPurger::class),
            new InsightsAggregator($conn, $this->createMock(ExchangeRateService::class)),
        );
        $service->restore($conn, self::TARGET, $zipContent);
    }

    /** @param array<string, string> $files */
    private function archive(bool $includesFiles, array $files = []): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'backup_') . '.zip';
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::CREATE);
        $zip->addFromString('manifest.json', json_encode(['version' => '1.0', 'includesFiles' => $includesFiles]));
        $zip->addFromString('data/invoice.json', json_encode([[
            'id' => 'inv-old',
            'company_id' => 'src',
            'number' => 'TST-1',
            'xml_path' => self::FOREIGN_PDF,
            'pdf_path' => self::FOREIGN_PDF,
            'signature_path' => self::FOREIGN_ZIP,
        ]]));
        $zip->addFromString('data/delivery_note.json', json_encode([[
            'id' => 'dn-old', 'company_id' => 'src', 'etransport_xml_path' => self::FOREIGN_PDF,
        ]]));
        $zip->addFromString('data/import_job.json', json_encode([[
            'id' => 'job-old', 'company_id' => 'src', 'storage_path' => self::FOREIGN_ZIP,
        ]]));
        $zip->addFromString('data/invoice_attachment.json', json_encode([[
            'id' => 'att-old', 'invoice_id' => 'inv-old', 'filename' => 'a.txt', 'storage_path' => self::FOREIGN_ZIP,
        ]]));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = file_get_contents($tmp);
        unlink($tmp);

        return $content;
    }

    /** @return list<array{table: string, row: array<string, mixed>}> */
    private function inserts(): array
    {
        $out = [];
        foreach ($this->statements as $statement) {
            if (preg_match('/^INSERT INTO `(\w+)` \((.+)\) VALUES/', $statement['sql'], $m)) {
                $names = array_map(fn (string $c) => trim($c, '` '), explode(',', $m[2]));
                $out[] = ['table' => $m[1], 'row' => array_combine($names, $statement['params'])];
            }
        }

        return $out;
    }

    /** @return list<array{sql: string, params: array}> */
    private function updates(): array
    {
        return array_values(array_filter($this->statements, fn (array $s) => str_starts_with($s['sql'], 'UPDATE')));
    }
}
