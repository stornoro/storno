<?php

namespace App\Tests\Unit;

use App\Entity\Company;
use App\Entity\User;
use App\Repository\OrganizationMembershipRepository;
use App\Service\Anaf\AnafTokenResolver;
use App\Service\Anaf\EFacturaClient;
use App\Service\Anaf\EFacturaSyncService;
use App\Service\NotificationService;
use App\Service\Webhook\WebhookDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The scheduler syncs every 30 minutes. A company without an ANAF token must tell its users
 * once, stay quiet on the next runs, and speak again only after a token worked in between.
 */
final class EFacturaSyncTokenMissingNoticeTest extends TestCase
{
    public function testTheMissingTokenIsAnnouncedOnceUntilATokenWorksAgain(): void
    {
        $company = new Company();
        $company->setName('Firma Test SRL');
        $company->setCif(98000123);
        $id = new \ReflectionProperty(Company::class, 'id');
        if ($company->getId() === null) {
            $id->setValue($company, Uuid::v7());
        }

        $token = null;
        $resolver = $this->createStub(AnafTokenResolver::class);
        $resolver->method('resolve')->willReturnCallback(function () use (&$token) {
            return $token;
        });

        $client = $this->createStub(EFacturaClient::class);
        $client->method('listMessages')->willReturn(['mesaje' => []]);

        $members = $this->createStub(OrganizationMembershipRepository::class);
        $members->method('findActiveUsersByCompany')->willReturn([new User()]);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('contains')->willReturn(true);

        $notified = [];
        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('createNotification')->willReturnCallback(
            function (User $user, string $type) use (&$notified) {
                $notified[] = $type;

                return new \App\Entity\Notification();
            },
        );

        $webhooks = $this->createMock(WebhookDispatcher::class);
        $webhooks->expects(self::exactly(2))->method('dispatchForCompany');

        $ctor = new \ReflectionMethod(EFacturaSyncService::class, '__construct');
        $args = [];
        foreach ($ctor->getParameters() as $p) {
            $type = $p->getType()->getName();
            $args[] = match ($type) {
                AnafTokenResolver::class => $resolver,
                EFacturaClient::class => $client,
                OrganizationMembershipRepository::class => $members,
                EntityManagerInterface::class => $em,
                NotificationService::class => $notifications,
                WebhookDispatcher::class => $webhooks,
                default => $this->createStub($type),
            };
        }
        $service = new EFacturaSyncService(...$args);

        $service->syncCompany($company);
        $service->syncCompany($company);
        $service->syncCompany($company);
        self::assertSame(['token.missing'], $notified);
        self::assertNotNull($company->getAnafTokenMissingNotifiedAt());

        $token = 'access-token';
        $service->syncCompany($company);
        self::assertNull($company->getAnafTokenMissingNotifiedAt());
        self::assertSame(['token.missing'], $notified);

        $token = null;
        $service->syncCompany($company);
        $service->syncCompany($company);
        self::assertSame(['token.missing', 'token.missing'], $notified);
    }
}
