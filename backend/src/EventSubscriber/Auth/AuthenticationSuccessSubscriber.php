<?php

namespace App\EventSubscriber\Auth;

use App\Entity\User;
use App\Service\Auth\LoginRecorder;
use DateInterval;
use DateTime;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;

final class AuthenticationSuccessSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private int $refreshTokeNTtl,
        private string $refreshTokenParameterName,
        private string $cookieName,
        private LoginRecorder $loginRecorder,
        private RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents()
    {
        return [
            Events::AUTHENTICATION_SUCCESS => 'onAuthenticationSuccess',
        ];
    }

    /**
     * Set a cookie after the User's authentication containing the refresh token needed to ask
     * a new JWT Token before it expires.
     * To get a new one, the client will make a request to /api/auth/refresh
     * with the cookie in the request headers.
     */
    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event)
    {
        $user = $event->getUser();

        if (!$user instanceof User) {
            return;
        }

        // Skip refresh token cookie when MFA challenge is pending
        $data = $event->getData();
        if (!empty($data['mfa_required'])) {
            return;
        }

        // A refresh is the same session continuing, not a sign-in.
        $request = $this->requestStack->getCurrentRequest();
        $route = $request?->attributes->get('_route');
        if ($route !== 'jwt_refresh' && $route !== 'gesdinet_jwt_refresh_token') {
            $this->loginRecorder->record($user, $request);
        }

        $refreshToken = $data[$this->refreshTokenParameterName] ?? null;
        if (!$refreshToken) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->setCookie(
            new Cookie(
                $this->cookieName,
                $refreshToken,
                (new DateTime())->add(new DateInterval('PT' . $this->refreshTokeNTtl . 'S')),
                '/',
                null,
                true,
                true,
                false,
                Cookie::SAMESITE_NONE
            )
        );
    }
}
