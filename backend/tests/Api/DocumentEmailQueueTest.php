<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\EmailLog;
use App\Entity\EmailSuppression;
use App\Entity\Organization;
use App\Service\SesEventProcessor;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Bulk invoice emails through the queue, the suppression list, the automatic pause of an
 * organization and the administrator's controls over them.
 */
class DocumentEmailQueueTest extends ApiTestCase
{
    private const DOMAIN = '@email-queue-test.example.test';

    private \DateTimeImmutable $startedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startedAt = new \DateTimeImmutable('-2 seconds');
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function cleanUp(): void
    {
        $db = $this->db();
        $logIds = $db->fetchFirstColumn(
            'SELECT id FROM email_log WHERE sent_at >= ? OR to_email LIKE ?',
            [$this->startedAt->format('Y-m-d H:i:s'), '%' . self::DOMAIN],
        );
        if ($logIds) {
            $in = implode(',', array_fill(0, \count($logIds), '?'));
            $db->executeStatement("DELETE FROM email_event WHERE email_log_id IN ($in)", $logIds);
            $db->executeStatement("DELETE FROM invoice_share_token WHERE email_log_id IN ($in)", $logIds);
            $db->executeStatement("DELETE FROM email_log WHERE id IN ($in)", $logIds);
        }
        $db->executeStatement('DELETE FROM email_suppression');
        $db->executeStatement('DELETE FROM email_unsubscribe WHERE email LIKE ?', ['%' . self::DOMAIN]);
        $db->executeStatement("DELETE FROM notification WHERE type = 'email.sending_paused'");

        foreach ($db->fetchAllAssociative("SELECT id, settings FROM organization WHERE settings LIKE '%\"email\"%'") as $row) {
            $settings = json_decode((string) $row['settings'], true) ?: [];
            unset($settings['email']);
            $db->executeStatement('UPDATE organization SET settings = ? WHERE id = ?', [json_encode((object) $settings), $row['id']]);
        }
    }

    /**
     * Outgoing, issued invoices of one company of the user, whose client has an email address.
     *
     * @return array{0: string, 1: list<array{id: string, email: string}>}
     */
    private function sendableInvoices(int $count): array
    {
        // Among the companies of the signed-in user, the one with the most invoices to send
        $companyIds = array_column($this->apiGet('/api/v1/companies')['data'], 'id');
        $companyId = (string) $this->db()->fetchOne(
            "SELECT i.company_id FROM invoice i JOIN client cl ON cl.id = i.client_id
             WHERE i.company_id IN (" . implode(',', array_fill(0, \count($companyIds), '?')) . ")
               AND i.direction = 'outgoing' AND i.status IN ('issued', 'validated')
               AND i.deleted_at IS NULL AND cl.email IS NOT NULL AND cl.email <> ''
             GROUP BY i.company_id ORDER BY COUNT(*) DESC LIMIT 1",
            $companyIds,
        );
        $found = $this->db()->fetchAllAssociative(
            "SELECT i.id AS id, cl.email AS email FROM invoice i JOIN client cl ON cl.id = i.client_id
             WHERE i.company_id = ? AND i.direction = 'outgoing' AND i.status IN ('issued', 'validated')
               AND i.deleted_at IS NULL AND cl.email IS NOT NULL AND cl.email <> ''
             ORDER BY i.id LIMIT " . $count,
            [$companyId],
        );
        self::assertCount($count, $found, 'The fixtures need outgoing invoices whose client has an email.');

        return [$companyId, $found];
    }

    private function firstOrganizationId(string $companyId): string
    {
        return (string) $this->db()->fetchOne('SELECT organization_id FROM company WHERE id = ?', [$companyId]);
    }

    public function testBulkEmailQueuesEveryInvoiceAndTheBatchCanBeFollowed(): void
    {
        $this->login();
        [$companyId, $invoices] = $this->sendableInvoices(2);
        $ids = array_column($invoices, 'id');

        $result = $this->apiPost('/api/v1/invoices/bulk-email', [
            'ids' => [...$ids, '01900000-0000-7000-8000-000000000000'],
        ], ['X-Company' => $companyId]);

        $this->assertResponseStatusCodeSame(202);
        self::assertSame(2, $result['queued'], json_encode($result));
        self::assertNotEmpty($result['batchId']);
        self::assertCount(1, $result['errors']);
        self::assertSame('Invoice not found.', $result['errors'][0]['error']);

        // The test environment handles the queue in the same process: both emails have left
        $status = $this->apiGet('/api/v1/invoices/bulk-email/' . $result['batchId'], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
        self::assertSame(2, $status['total']);
        self::assertSame(0, $status['queued']);
        self::assertSame(2, $status['sent'], json_encode($status));
        self::assertTrue($status['done']);
        self::assertSame([], $status['failures']);

        $history = $this->apiGet('/api/v1/invoices/' . $ids[0] . '/emails', ['X-Company' => $companyId]);
        self::assertSame($result['batchId'], $history[0]['batchId'] ?? null);
        self::assertSame('sent', $history[0]['status']);
    }

    public function testBulkEmailValidatesTheList(): void
    {
        $this->login();
        $companyId = $this->getFirstCompanyId();

        $this->apiPost('/api/v1/invoices/bulk-email', ['ids' => []], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(400);

        $this->apiPost('/api/v1/invoices/bulk-email', ['ids' => array_fill(0, 501, 'x')], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(400);

        $this->apiGet('/api/v1/invoices/bulk-email/01900000-0000-7000-8000-000000000000', ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testSuppressedAddressIsRefusedUntilAnAdministratorRemovesIt(): void
    {
        $this->login();
        [$companyId, $invoices] = $this->sendableInvoices(1);
        ['id' => $invoiceId, 'email' => $email] = $invoices[0];

        $this->login('superadmin@storno.ro');
        $row = $this->apiPost('/api/v1/admin/email-suppressions', ['email' => strtoupper($email), 'detail' => 'test']);
        $this->assertResponseStatusCodeSame(201);
        self::assertSame(mb_strtolower($email), $row['email']);
        self::assertSame('manual', $row['reason']);

        $list = $this->apiGet('/api/v1/admin/email-suppressions?search=' . urlencode($email));
        self::assertSame(1, $list['total']);

        $this->login();
        $single = $this->apiPost('/api/v1/invoices/' . $invoiceId . '/email', ['to' => $email], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame('EMAIL_RECIPIENT_SUPPRESSED', $single['code']);

        $bulk = $this->apiPost('/api/v1/invoices/bulk-email', ['ids' => [$invoiceId]], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
        self::assertSame(0, $bulk['queued']);
        self::assertNull($bulk['batchId']);
        self::assertSame('EMAIL_RECIPIENT_SUPPRESSED', $bulk['errors'][0]['code']);

        $this->login('superadmin@storno.ro');
        $this->apiDelete('/api/v1/admin/email-suppressions/' . $row['id']);
        $this->assertResponseStatusCodeSame(204);

        $this->login();
        $this->apiPost('/api/v1/invoices/' . $invoiceId . '/email', ['to' => $email], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testAdministratorSetsTheDailyLimitAndPausesSending(): void
    {
        $this->login();
        [$companyId, $invoices] = $this->sendableInvoices(1);
        ['id' => $invoiceId, 'email' => $email] = $invoices[0];
        $orgId = $this->firstOrganizationId($companyId);

        $this->login('superadmin@storno.ro');
        $detail = $this->apiGet('/api/v1/admin/organizations/' . $orgId);
        $this->assertResponseStatusCodeSame(200);
        self::assertFalse($detail['email']['paused']);
        self::assertNull($detail['email']['dailyLimitOverride']);
        self::assertSame($detail['email']['planDailyLimit'], $detail['email']['dailyLimit']);
        self::assertSame(5000, $detail['email']['dailyLimitCeiling']);

        $tooHigh = $this->apiPatch('/api/v1/admin/organizations/' . $orgId, ['emailDailyLimit' => 5001]);
        $this->assertResponseStatusCodeSame(400);
        self::assertSame('EMAIL_OWN_SENDER_REQUIRED', $tooHigh['code']);

        $this->apiPatch('/api/v1/admin/organizations/' . $orgId, ['emailDailyLimit' => 0]);
        $this->assertResponseStatusCodeSame(400);

        $updated = $this->apiPatch('/api/v1/admin/organizations/' . $orgId, ['emailDailyLimit' => 4321, 'emailSendingPaused' => true]);
        $this->assertResponseStatusCodeSame(200);
        self::assertSame(4321, $updated['email']['dailyLimit']);
        self::assertSame(4321, $updated['email']['dailyLimitOverride']);
        self::assertTrue($updated['email']['paused']);
        self::assertArrayHasKey('emailDailyLimit', $updated['changes']);

        $this->login();
        $blocked = $this->apiPost('/api/v1/invoices/' . $invoiceId . '/email', ['to' => $email], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(403);
        self::assertSame('EMAIL_SENDING_PAUSED', $blocked['code']);

        $this->login('superadmin@storno.ro');
        $resumed = $this->apiPatch('/api/v1/admin/organizations/' . $orgId, ['emailDailyLimit' => null, 'emailSendingPaused' => false]);
        self::assertFalse($resumed['email']['paused']);
        self::assertNotNull($resumed['email']['resumedAt']);
        self::assertNull($resumed['email']['dailyLimitOverride']);

        $this->login();
        $this->apiPost('/api/v1/invoices/' . $invoiceId . '/email', ['to' => $email], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testHardBounceSuppressesTheAddressAndAComplaintUnsubscribesIt(): void
    {
        $this->login();
        $companyId = $this->getFirstCompanyId();
        $company = $this->em()->getRepository(Company::class)->find(Uuid::fromString($companyId));

        $bounced = $this->platformEmail($company, 'gone' . self::DOMAIN);
        $soft = $this->platformEmail($company, 'full' . self::DOMAIN);
        $reported = $this->platformEmail($company, 'annoyed' . self::DOMAIN);
        $this->em()->flush();

        $processor = static::getContainer()->get(SesEventProcessor::class);
        $processor->process($this->bounce($bounced, 'Permanent'));
        $processor->process($this->bounce($soft, 'Transient'));
        $processor->process($this->sesEvent($reported, 'Complaint', [
            'complaint' => ['complainedRecipients' => [['emailAddress' => $reported->getToEmail()]], 'timestamp' => date('c')],
        ]));

        $suppressions = $this->em()->getRepository(EmailSuppression::class);
        $row = $suppressions->findOneBy(['email' => 'gone' . self::DOMAIN]);
        self::assertNotNull($row, 'a mailbox that does not exist is suppressed');
        self::assertSame(EmailSuppression::REASON_HARD_BOUNCE, $row->getReason());
        self::assertTrue($row->getEmailLogId()?->equals($bounced->getId()));
        self::assertNull($suppressions->findOneBy(['email' => 'full' . self::DOMAIN]), 'a full mailbox is not');

        self::assertSame(1, (int) $this->db()->fetchOne(
            "SELECT COUNT(*) FROM email_unsubscribe WHERE email = ? AND company_id = ? AND category = 'complaint'",
            ['annoyed' . self::DOMAIN, $companyId],
        ));

        // The same event delivered twice changes nothing
        $processor->process($this->bounce($bounced, 'Permanent'));
        self::assertSame(1, $suppressions->count(['email' => 'gone' . self::DOMAIN]));
    }

    public function testTooManyBouncesPauseTheOrganization(): void
    {
        $this->login();
        [$companyId, $invoices] = $this->sendableInvoices(1);
        ['id' => $invoiceId, 'email' => $email] = $invoices[0];
        $orgId = $this->firstOrganizationId($companyId);
        $company = $this->em()->getRepository(Company::class)->find(Uuid::fromString($companyId));

        $logs = [];
        for ($i = 0; $i < 50; $i++) {
            $logs[] = $this->platformEmail($company, sprintf('recipient%02d%s', $i, self::DOMAIN));
        }
        $this->em()->flush();

        $processor = static::getContainer()->get(SesEventProcessor::class);
        $paused = fn (): bool => str_contains(
            (string) $this->db()->fetchOne('SELECT settings FROM organization WHERE id = ?', [$orgId]),
            'pausedAt',
        );

        // 3 of 50 is 6% at most: under the 8% line
        foreach (\array_slice($logs, 0, 3) as $log) {
            $processor->process($this->bounce($log, 'Permanent'));
        }
        self::assertFalse($paused());

        // 6 bounces among these 50 emails and the few the fixtures add is past it
        foreach (\array_slice($logs, 3, 3) as $log) {
            $processor->process($this->bounce($log, 'Permanent'));
        }
        self::assertTrue($paused(), 'more than 8% bounced: the organization stops sending');
        self::assertGreaterThan(0, (int) $this->db()->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'email.sending_paused'"));

        $blocked = $this->apiPost('/api/v1/invoices/' . $invoiceId . '/email', ['to' => $email], ['X-Company' => $companyId]);
        $this->assertResponseStatusCodeSame(403);
        self::assertSame('EMAIL_SENDING_PAUSED', $blocked['code']);

        $bulk = $this->apiPost('/api/v1/invoices/bulk-email', ['ids' => [$invoiceId]], ['X-Company' => $companyId]);
        self::assertSame(0, $bulk['queued']);
        self::assertSame('EMAIL_SENDING_PAUSED', $bulk['errors'][0]['code']);

        // After the administrator resumes it, the old bounces no longer count
        $this->login('superadmin@storno.ro');
        $state = $this->apiPatch('/api/v1/admin/organizations/' . $orgId, ['emailSendingPaused' => false]);
        self::assertFalse($state['email']['paused']);
        self::assertSame(0, $state['email']['reputation']['bounced']);
    }

    private function platformEmail(Company $company, string $to): EmailLog
    {
        $log = (new EmailLog())
            ->setCompany($company)
            ->setToEmail($to)
            ->setSubject('Factura TST0001')
            ->setCategory('invoice')
            ->setSesMessageId('test-' . Uuid::v7()->toRfc4122());
        $this->em()->persist($log);

        return $log;
    }

    private function bounce(EmailLog $log, string $type): array
    {
        return $this->sesEvent($log, 'Bounce', ['bounce' => [
            'bounceType' => $type,
            'bounceSubType' => 'General',
            'bouncedRecipients' => [['emailAddress' => $log->getToEmail(), 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
            'timestamp' => date('c'),
        ]]);
    }

    private function sesEvent(EmailLog $log, string $type, array $detail): array
    {
        return ['Message' => json_encode($detail + [
            'notificationType' => $type,
            'mail' => ['messageId' => $log->getSesMessageId(), 'destination' => [$log->getToEmail()]],
        ])];
    }
}
