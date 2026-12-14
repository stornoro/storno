<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refusal for routes that change how a user signs in (password, passkeys, MFA) when the
 * account is locked by an administrator.
 */
final class PasswordLockGuard
{
    public const CODE = 'PASSWORD_LOCKED';

    public static function deny(User $user): ?JsonResponse
    {
        if (!$user->isPasswordLocked()) {
            return null;
        }

        return new JsonResponse([
            'error' => 'Sign-in settings for this account are managed by the administrator.',
            'code' => self::CODE,
        ], Response::HTTP_FORBIDDEN);
    }
}
