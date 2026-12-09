<?php

namespace App\Tests\Unit;

use App\DTO\Anaf\ValidationResult;
use App\Entity\Company;
use App\Entity\DeliveryNote;
use App\Entity\User;
use App\Enum\DeliveryNoteStatus;
use App\Manager\DeliveryNoteManager;
use App\Manager\InvoiceManager;
use App\Message\Anaf\SubmitETransportMessage;
use App\Repository\ClientRepository;
use App\Repository\DeliveryNoteRepository;
use App\Repository\DocumentSeriesRepository;
use App\Repository\ProformaInvoiceRepository;
use App\Service\Anaf\AnafTokenResolver;
use App\Service\Anaf\ETransportValidator;
use App\Service\Anaf\ETransportXmlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * submitToETransport with a queue that does not run within the request, as in production:
 * what the caller gets back before any worker has touched the note.
 */
class DeliveryNoteETransportSubmitTest extends TestCase
{
    private ETransportValidator&MockObject $validator;
    private ETransportXmlGenerator&MockObject $generator;
    private AnafTokenResolver&MockObject $tokens;
    private MessageBusInterface&MockObject $bus;
    private DeliveryNoteManager $manager;

    protected function setUp(): void
    {
        $this->validator = $this->createMock(ETransportValidator::class);
        $this->generator = $this->createMock(ETransportXmlGenerator::class);
        $this->generator->method('generateNotification')->willReturn('<eTransport/>');
        $this->tokens = $this->createMock(AnafTokenResolver::class);
        $this->bus = $this->createMock(MessageBusInterface::class);

        $this->manager = new DeliveryNoteManager(
            $this->createMock(DeliveryNoteRepository::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(DocumentSeriesRepository::class),
            $this->createMock(ClientRepository::class),
            $this->createMock(InvoiceManager::class),
            $this->createMock(ProformaInvoiceRepository::class),
            $this->bus,
            $this->validator,
            $this->generator,
            $this->tokens,
        );
    }

    private function issuedNote(): DeliveryNote
    {
        $note = new DeliveryNote();
        $note->setCompany(new Company());
        $note->setStatus(DeliveryNoteStatus::ISSUED);

        return $note;
    }

    private function expectQueued(): void
    {
        $this->bus->expects($this->once())->method('dispatch')
            ->with($this->isInstanceOf(SubmitETransportMessage::class))
            ->willReturnCallback(static fn (object $m) => new Envelope($m));
    }

    public function testMissingDataIsAnsweredAtOnceAndNothingIsQueued(): void
    {
        $this->validator->method('validateEntity')->willReturn([
            ['rule' => 'BR-206', 'message' => 'Linia 1: codul tarifar este obligatoriu.', 'severity' => 'fatal'],
            ['rule' => 'BR-218', 'message' => 'Linia 1: greutatea bruta este obligatorie.', 'severity' => 'fatal'],
        ]);
        $this->bus->expects($this->never())->method('dispatch');

        $note = $this->issuedNote();
        $this->manager->submitToETransport($note, new User());

        $this->assertSame('validation_failed', $note->getEtransportStatus());
        $this->assertSame(
            "[BR-206] Linia 1: codul tarifar este obligatoriu.\n[BR-218] Linia 1: greutatea bruta este obligatorie.",
            $note->getEtransportErrorMessage(),
        );
        $this->assertNotNull($note->getEtransportSubmittedAt());
    }

    public function testXsdErrorsAreAnsweredAtOnce(): void
    {
        $this->validator->method('validateEntity')->willReturn([]);
        $this->validator->method('validateXml')->willReturn([
            ['rule' => 'XSD', 'message' => "Element 'bunuriTransportate': attribute 'greutateNeta' is not valid.", 'severity' => 'fatal'],
        ]);
        $this->validator->expects($this->never())->method('validateSchematron');
        $this->bus->expects($this->never())->method('dispatch');

        $note = $this->issuedNote();
        $this->manager->submitToETransport($note, new User());

        $this->assertSame('validation_failed', $note->getEtransportStatus());
        $this->assertStringStartsWith('[XSD] ', $note->getEtransportErrorMessage());
    }

    public function testMissingAnafTokenIsAnsweredAtOnce(): void
    {
        $this->validator->method('validateEntity')->willReturn([]);
        $this->validator->method('validateXml')->willReturn([]);
        $this->validator->method('validateSchematron')->willReturn(ValidationResult::valid());
        $this->tokens->method('resolve')->willReturn(null);
        $this->bus->expects($this->never())->method('dispatch');

        $note = $this->issuedNote();
        $this->manager->submitToETransport($note, new User());

        $this->assertSame('upload_failed', $note->getEtransportStatus());
        $this->assertSame('No valid ANAF token found for this company.', $note->getEtransportErrorMessage());
    }

    public function testAValidNoteIsQueuedAsPending(): void
    {
        $this->validator->method('validateEntity')->willReturn([]);
        $this->validator->method('validateXml')->willReturn([]);
        $this->validator->method('validateSchematron')->willReturn(ValidationResult::valid());
        $this->tokens->method('resolve')->willReturn('token');
        $this->expectQueued();

        $note = $this->issuedNote();
        $this->manager->submitToETransport($note, new User());

        $this->assertSame('pending', $note->getEtransportStatus());
        $this->assertNull($note->getEtransportErrorMessage());
    }

    public function testAValidatorThatCannotRunLeavesTheDecisionToTheWorker(): void
    {
        $this->validator->method('validateEntity')->willReturn([]);
        $this->validator->method('validateXml')->willThrowException(new \RuntimeException('libxml is not available'));
        $this->expectQueued();

        $note = $this->issuedNote();
        $this->manager->submitToETransport($note, new User());

        $this->assertSame('pending', $note->getEtransportStatus());
    }

    public function testADraftIsStillRefusedBeforeAnyCheck(): void
    {
        $this->validator->expects($this->never())->method('validateEntity');
        $note = new DeliveryNote();
        $note->setCompany(new Company());

        $this->expectException(\DomainException::class);
        $this->manager->submitToETransport($note, new User());
    }
}
