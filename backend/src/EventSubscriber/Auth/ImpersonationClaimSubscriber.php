<?php

namespace App\EventSubscriber\Auth;

use App\Security\ImpersonationContext;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the "impersonator" claim of an impersonation JWT on the security token, so the
 * audit trail can name the admin behind each change.
 */
final class ImpersonationClaimSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            Events::JWT_AUTHENTICATED => 'onJwtAuthenticated',
        ];
    }

    public function onJwtAuthenticated(JWTAuthenticatedEvent $event): void
    {
        $impersonator = $event->getPayload()['impersonator'] ?? null;
        if (\is_string($impersonator) && $impersonator !== '') {
            $event->getToken()->setAttribute(ImpersonationContext::TOKEN_ATTRIBUTE, $impersonator);
        }
    }
}
