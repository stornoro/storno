<?php

namespace App\EventSubscriber\Auth;

use App\Entity\User;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\ExpiredTokenException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stamps every JWT with the user's session version and refuses one whose version is stale.
 *
 * A password change or reset raises the version (SessionRevoker), which ends the JWTs issued before it
 * without waiting for their one hour to pass. A JWT with no version claim was issued by a release
 * older than this check and is accepted until it expires.
 */
final class SessionVersionSubscriber implements EventSubscriberInterface
{
    public const CLAIM = 'sv';

    public static function getSubscribedEvents(): array
    {
        return [
            Events::JWT_CREATED => 'onJwtCreated',
            Events::JWT_AUTHENTICATED => 'onJwtAuthenticated',
        ];
    }

    public function onJwtCreated(JWTCreatedEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $payload = $event->getData();
        $payload[self::CLAIM] = $user->getTokenVersion();
        $event->setData($payload);
    }

    public function onJwtAuthenticated(JWTAuthenticatedEvent $event): void
    {
        $payload = $event->getPayload();
        if (!\array_key_exists(self::CLAIM, $payload)) {
            return;
        }

        $user = $event->getToken()->getUser();
        if ($user instanceof User && (int) $payload[self::CLAIM] !== $user->getTokenVersion()) {
            // Reported as an expired token: every client already answers that with a refresh, then a sign-in.
            throw new ExpiredTokenException();
        }
    }
}
