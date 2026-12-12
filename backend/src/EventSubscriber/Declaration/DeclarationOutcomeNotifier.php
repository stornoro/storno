<?php

declare(strict_types=1);

namespace App\EventSubscriber\Declaration;

use App\Entity\TaxDeclaration;
use App\Event\Declaration\DeclarationAcceptedEvent;
use App\Event\Declaration\DeclarationRejectedEvent;
use App\Event\Declaration\DeclarationRetryExhaustedEvent;
use App\Repository\OrganizationMembershipRepository;
use App\Service\NotificationService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells the company's users how a filing ended: accepted by ANAF, rejected, or still failing after
 * every automatic retry. In-app, push and e-mail follow each user's notification preferences.
 * A failure here never undoes the status change that triggered it.
 */
class DeclarationOutcomeNotifier implements EventSubscriberInterface
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly OrganizationMembershipRepository $memberships,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            DeclarationAcceptedEvent::class => 'onAccepted',
            DeclarationRejectedEvent::class => 'onRejected',
            DeclarationRetryExhaustedEvent::class => 'onRetryExhausted',
        ];
    }

    public function onAccepted(DeclarationAcceptedEvent $event): void
    {
        $this->notify($event->getDeclaration(), 'declaration.accepted', 'accepted');
    }

    public function onRejected(DeclarationRejectedEvent $event): void
    {
        $this->notify($event->getDeclaration(), 'declaration.rejected', 'rejected');
    }

    public function onRetryExhausted(DeclarationRetryExhaustedEvent $event): void
    {
        $this->notify($event->getDeclaration(), 'declaration.retry_exhausted', 'retry_exhausted');
    }

    /** Title and message columns hold 255 characters; ANAF's reason can be longer. The full reason stays in data. */
    private static function fit(string $text): string
    {
        return mb_strlen($text) > 255 ? rtrim(mb_substr($text, 0, 254)) . '…' : $text;
    }

    private function notify(TaxDeclaration $declaration, string $type, string $key): void
    {
        try {
            $company = $declaration->getCompany();
            if ($company === null) {
                return;
            }
            $period = $declaration->getMonth() !== null
                ? sprintf('%02d/%d', $declaration->getMonth(), $declaration->getYear())
                : (string) $declaration->getYear();
            $id = (string) $declaration->getId();

            foreach ($this->memberships->findActiveUsersByCompany($company) as $user) {
                $locale = $user->getLocale() ?? 'ro';
                $params = [
                    '%company%' => $company->getName() ?? '-',
                    '%type%' => strtoupper($declaration->getType()->value),
                    '%period%' => $period,
                    '%index%' => $declaration->getAnafUploadId() ?? '-',
                    '%reason%' => mb_substr((string) $declaration->getErrorMessage(), 0, 160),
                ];
                $this->notifications->createNotification(
                    $user,
                    $type,
                    self::fit($this->translator->trans('notification.declaration.' . $key . '.title', $params, 'notifications', $locale)),
                    self::fit($this->translator->trans('notification.declaration.' . $key . '.message', $params, 'notifications', $locale)),
                    [
                        'declarationId' => $id,
                        'declarationType' => $declaration->getType()->value,
                        'companyId' => (string) $company->getId(),
                        'companyName' => $company->getName(),
                        'periodLabel' => $period,
                        'index' => $declaration->getAnafUploadId(),
                        'outcome' => $key,
                        'reason' => $declaration->getErrorMessage(),
                        'url' => '/declarations/' . $id,
                    ],
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('Declaration outcome notification failed.', ['declarationId' => (string) $declaration->getId(), 'type' => $type, 'error' => $e->getMessage()]);
        }
    }
}
