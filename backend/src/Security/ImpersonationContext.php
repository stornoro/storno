<?php

namespace App\Security;

use Symfony\Bundle\SecurityBundle\Security;

/**
 * Tells whether the current request runs on an impersonation JWT and who the admin is.
 * The claim is copied onto the security token by ImpersonationClaimSubscriber.
 */
class ImpersonationContext
{
    public const TOKEN_ATTRIBUTE = 'impersonator';

    public function __construct(
        private readonly Security $security,
    ) {}

    public function getImpersonatorId(): ?string
    {
        $token = $this->security->getToken();
        if ($token === null || !$token->hasAttribute(self::TOKEN_ATTRIBUTE)) {
            return null;
        }

        $id = $token->getAttribute(self::TOKEN_ATTRIBUTE);

        return \is_string($id) && $id !== '' ? $id : null;
    }
}
