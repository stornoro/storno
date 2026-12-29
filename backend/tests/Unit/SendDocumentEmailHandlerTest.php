<?php

namespace App\Tests\Unit;

use App\Entity\EmailLog;
use App\Entity\Invoice;
use App\Enum\EmailStatus;
use App\Exception\EmailDeliveryFailedException;
use App\Exception\EmailSendBlockedException;
use App\Message\SendDocumentEmailMessage;
use App\MessageHandler\SendDocumentEmailHandler;
use App\Repository\EmailLogRepository;
use App\Repository\EmailTemplateRepository;
use App\Service\InvoiceEmailService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A queued email is tried again when the mail server refuses it, a fixed number of
 * times, and never when the guard blocks it.
 */
class SendDocumentEmailHandlerTest extends TestCase
{
    /** @var list<array{0: SendDocumentEmailMessage, 1: int}> message and delay in ms */
    private array $dispatched = [];

    private function handler(EmailLog $log, ?\Throwable $failure): SendDocumentEmailHandler
    {
        $logs = $this->createMock(EmailLogRepository::class);
        $logs->method('find')->willReturn($log);

        $service = $this->createMock(InvoiceEmailService::class);
        $send = $service->method('send');
        if ($failure) {
            // send() marks the row as failed before it throws
            $send->willReturnCallback(static function () use ($log, $failure) {
                if ($failure instanceof EmailDeliveryFailedException) {
                    $log->setStatus(EmailStatus::FAILED)->setErrorMessage('421 throttled');
                }
                throw $failure;
            });
        } else {
            $send->willReturnCallback(static fn () => $log->setStatus(EmailStatus::SENT));
        }

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []) {
            $delay = 0;
            foreach ($stamps as $stamp) {
                if ($stamp instanceof DelayStamp) {
                    $delay = $stamp->getDelay();
                }
            }
            $this->dispatched[] = [$message, $delay];

            return new Envelope($message);
        });

        return new SendDocumentEmailHandler(
            $logs,
            $this->createMock(EmailTemplateRepository::class),
            $service,
            $this->createMock(EntityManagerInterface::class),
            $bus,
            new NullLogger(),
        );
    }

    private function queuedLog(): EmailLog
    {
        return (new EmailLog())
            ->setInvoice(new Invoice())
            ->setToEmail('client@example.com')
            ->setSubject('Factura TST0001')
            ->setStatus(EmailStatus::QUEUED);
    }

    private function message(EmailLog $log, int $attempt = 0): SendDocumentEmailMessage
    {
        return new SendDocumentEmailMessage((string) $log->getId(), 'Subiect', null, null, $attempt);
    }

    public function testSentEmailIsNotQueuedAgain(): void
    {
        $log = $this->queuedLog();
        ($this->handler($log, null))($this->message($log));

        self::assertSame(EmailStatus::SENT, $log->getStatus());
        self::assertSame([], $this->dispatched);
    }

    public function testRefusedDeliveryGoesBackToTheQueueWithAGrowingDelay(): void
    {
        $expected = [[60, 90], [300, 330], [900, 930], [3600, 3630]];

        foreach ($expected as $attempt => [$min, $max]) {
            $this->dispatched = [];
            $log = $this->queuedLog();
            ($this->handler($log, new EmailDeliveryFailedException('Failed to send email: 421 throttled')))($this->message($log, $attempt));

            self::assertSame(EmailStatus::QUEUED, $log->getStatus(), "attempt $attempt keeps the email waiting");
            self::assertCount(1, $this->dispatched);
            [$next, $delay] = $this->dispatched[0];
            self::assertSame($attempt + 1, $next->attempt);
            self::assertSame('Subiect', $next->subject);
            self::assertGreaterThanOrEqual($min * 1000, $delay);
            self::assertLessThanOrEqual($max * 1000, $delay);
        }
    }

    public function testTheLastAttemptLeavesTheEmailFailed(): void
    {
        $log = $this->queuedLog();
        ($this->handler($log, new EmailDeliveryFailedException('Failed to send email: 421 throttled')))(
            $this->message($log, SendDocumentEmailHandler::MAX_ATTEMPTS - 1),
        );

        self::assertSame(EmailStatus::FAILED, $log->getStatus());
        self::assertSame('421 throttled', $log->getErrorMessage());
        self::assertSame([], $this->dispatched);
    }

    public function testBlockedEmailFailsAtOnce(): void
    {
        $log = $this->queuedLog();
        $block = new EmailSendBlockedException('Email sending is paused for this organization.', EmailSendBlockedException::CODE_SENDING_PAUSED, 403);
        ($this->handler($log, $block))($this->message($log));

        self::assertSame(EmailStatus::FAILED, $log->getStatus());
        self::assertSame('Email sending is paused for this organization.', $log->getErrorMessage());
        self::assertSame([], $this->dispatched);
    }

    public function testEmailThatIsNoLongerQueuedIsLeftAlone(): void
    {
        $log = $this->queuedLog()->setStatus(EmailStatus::SENT);
        $handler = $this->handler($log, new \LogicException('send() must not run'));
        $handler($this->message($log));

        self::assertSame(EmailStatus::SENT, $log->getStatus());
        self::assertSame([], $this->dispatched);
    }
}
