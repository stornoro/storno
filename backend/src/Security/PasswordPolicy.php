<?php

namespace App\Security;

/**
 * The one rule for a password a user chooses: registration, reset and change all go through it.
 * It is checked on new passwords only, so an account whose password predates the rule still signs in.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;

    /** Symfony refuses to hash anything longer. */
    public const MAX_LENGTH = 4096;

    /** Returns the reason a new password is refused, or null when it is acceptable. */
    public static function violation(mixed $password): ?string
    {
        if (!\is_string($password) || mb_strlen($password) < self::MIN_LENGTH) {
            return sprintf('Password must be at least %d characters.', self::MIN_LENGTH);
        }

        if (\strlen($password) > self::MAX_LENGTH) {
            return 'Password is too long.';
        }

        return null;
    }
}
