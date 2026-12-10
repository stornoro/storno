<?php

namespace App\Tests\Unit;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** app:logs:purge removes old log rows in batches and leaves document email history alone. */
class PurgeLogsCommandTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $this->db->executeStatement("DELETE FROM processed_webhook_event WHERE event_id LIKE 'purge-test-%'");
        $this->db->executeStatement("DELETE FROM telemetry_instance_day WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'");
        $this->db->executeStatement("DELETE FROM telemetry_instance WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'");
        $this->db->executeStatement("DELETE FROM email_log WHERE to_email = 'purge-test@example.test'");
    }

    public function testDeletesOldRowsInBatchesAndKeepsRecentOnes(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->db->insert('processed_webhook_event', ['event_id' => "purge-test-old-$i", 'event_type' => 'x', 'processed_at' => '2020-01-01 00:00:00']);
        }
        $this->db->insert('processed_webhook_event', ['event_id' => 'purge-test-new', 'event_type' => 'x', 'processed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);

        $tester = $this->runPurge(['--batch-size' => '2']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM processed_webhook_event WHERE event_id LIKE 'purge-test-%'"));
        self::assertSame('purge-test-new', $this->db->fetchOne("SELECT event_id FROM processed_webhook_event WHERE event_id LIKE 'purge-test-%'"));
    }

    public function testOnlyOldLifecycleEmailsAreDeleted(): void
    {
        $row = ['to_email' => 'purge-test@example.test', 'subject' => 's', 'status' => 'sent'];
        $this->db->insert('email_log', $row + ['id' => '00000000-0000-4000-8000-0000000000a1', 'category' => 'dunning', 'sent_at' => '2020-01-01 00:00:00']);
        $this->db->insert('email_log', $row + ['id' => '00000000-0000-4000-8000-0000000000a2', 'category' => 'dunning', 'sent_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $this->db->insert('email_log', $row + ['id' => '00000000-0000-4000-8000-0000000000a3', 'category' => 'invoice', 'sent_at' => '2020-01-01 00:00:00']);
        $this->db->insert('email_log', $row + ['id' => '00000000-0000-4000-8000-0000000000a4', 'category' => 'statement', 'sent_at' => '2020-01-01 00:00:00']);

        $this->runPurge([]);

        $left = $this->db->fetchFirstColumn("SELECT id FROM email_log WHERE to_email = 'purge-test@example.test' ORDER BY id");
        self::assertSame([
            '00000000-0000-4000-8000-0000000000a2', // recent
            '00000000-0000-4000-8000-0000000000a3', // document category
            '00000000-0000-4000-8000-0000000000a4', // not a lifecycle category
        ], $left);
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->db->insert('processed_webhook_event', ['event_id' => 'purge-test-old', 'event_type' => 'x', 'processed_at' => '2020-01-01 00:00:00']);

        $this->runPurge(['--dry-run' => true]);

        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM processed_webhook_event WHERE event_id = 'purge-test-old'"));
    }

    /** Instances last seen 200 days ago go with their day rows; day rows past 90 days go from a live instance. */
    private function seedTelemetryInstances(): void
    {
        $recent = (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');
        $old = (new \DateTimeImmutable('-200 days'))->format('Y-m-d H:i:s');
        foreach (['purgeaaaaaa1' => $old, 'purgeaaaaaa2' => $recent] as $suffix => $seen) {
            $this->db->insert('telemetry_instance', [
                'id' => '00000000-0000-4000-8000-' . substr($suffix, -12), 'instance_id' => '00000000-0000-4000-8000-' . $suffix,
                'first_seen_at' => $seen, 'last_seen_at' => $seen, 'version' => '1.0.0', 'edition' => 'community',
                'php_version' => '8.2', 'counts' => '{}', 'token_hash' => str_repeat('0', 64), 'verified' => 0,
            ]);
        }
        $day = static fn (int $ago): string => (new \DateTimeImmutable("-$ago days", new \DateTimeZone('UTC')))->format('Y-m-d');
        $rows = [
            ['purgeaaaaaa1', $day(10)],   // recent day of a purged instance: goes with it
            ['purgeaaaaaa2', $day(100)],  // old day of a live instance: purged
            ['purgeaaaaaa2', $day(5)],    // kept
        ];
        foreach ($rows as $i => [$suffix, $d]) {
            $this->db->insert('telemetry_instance_day', ['id' => '00000000-0000-4000-8000-00000000d00' . $i, 'instance_id' => '00000000-0000-4000-8000-' . $suffix, 'day' => $d, 'events' => '{}', 'platforms' => '{}']);
        }
    }

    public function testInstanceTelemetryRetentionDryRunCountsAndDeletesNothing(): void
    {
        $this->seedTelemetryInstances();

        $tester = $this->runPurge(['--dry-run' => true]);

        // Other rows in the shared database can only add to what this test seeded.
        self::assertGreaterThanOrEqual(2, $this->tableCount($tester->getDisplay(), 'telemetry_instance_day'), 'an old day row and the day row of a stale instance');
        self::assertGreaterThanOrEqual(1, $this->tableCount($tester->getDisplay(), 'telemetry_instance'));
        self::assertSame(2, (int) $this->db->fetchOne("SELECT COUNT(*) FROM telemetry_instance WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'"));
        self::assertSame(3, (int) $this->db->fetchOne("SELECT COUNT(*) FROM telemetry_instance_day WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'"));
    }

    public function testInstanceTelemetryRetentionDeletesOldDaysAndStaleInstances(): void
    {
        $this->seedTelemetryInstances();

        $tester = $this->runPurge([]);

        self::assertGreaterThanOrEqual(2, $this->tableCount($tester->getDisplay(), 'telemetry_instance_day'));
        self::assertSame(['00000000-0000-4000-8000-purgeaaaaaa2'], $this->db->fetchFirstColumn("SELECT instance_id FROM telemetry_instance WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'"));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM telemetry_instance_day WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'"));
    }

    public function testInstanceTelemetryRetentionOptionsMoveTheCutoffs(): void
    {
        $this->seedTelemetryInstances();

        $this->runPurge(['--telemetry-instance-day-days' => '2', '--telemetry-instance-days' => '2000']);

        self::assertSame(2, (int) $this->db->fetchOne("SELECT COUNT(*) FROM telemetry_instance WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'"), 'no instance is that old');
        self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM telemetry_instance_day WHERE instance_id LIKE '00000000-0000-4000-8000-purge%'"), 'every day row is older than 2 days');
    }

    private function tableCount(string $display, string $table): int
    {
        // The table rows read "| telemetry_instance_day | 1 |"; the purged-instances row has its own label.
        return array_sum(array_map(
            static fn (string $line): int => preg_match('/^\s*\|?\s*' . preg_quote($table, '/') . '(?: \(purged instances\))?\s+(\d+)/', $line, $m) === 1 ? (int) $m[1] : 0,
            explode("\n", $display),
        ));
    }

    private function runPurge(array $input): CommandTester
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:logs:purge'));
        $tester->execute($input);

        return $tester;
    }
}
