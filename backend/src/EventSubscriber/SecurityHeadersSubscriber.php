<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Security headers on every API response, so an instance gets them without relying on the reverse
 * proxy in front of it. A header a controller already set is left as it is.
 *
 * The framing headers go on JSON only: PDF and image responses are shown inside frames by the app.
 */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];

        if (str_contains((string) $headers->get('Content-Type'), 'json')) {
            $defaults['X-Frame-Options'] = 'DENY';
            $defaults['Content-Security-Policy'] = "default-src 'none'; frame-ancestors 'none'";
        }

        // Only over TLS, and without includeSubDomains: a self-hosted domain may serve other things over HTTP.
        if ($event->getRequest()->isSecure()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($defaults as $name => $value) {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        }
    }
}
