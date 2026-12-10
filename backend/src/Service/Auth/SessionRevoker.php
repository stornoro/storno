<?php

namespace App\Service\Auth;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGeneratorInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ends the sessions of a user after a credential change.
 *
 * Two things carry a session: the JWT (one hour) and the refresh token (30 days). The refresh tokens
 * are deleted, and the session version on the user is raised so the JWTs already issued are refused
 * by SessionVersionSubscriber on their next request.
 */
final class SessionRevoker
{
    public function __construct(
        private readonly Connection $connection,
        private readonly JWTTokenManagerInterface $jwtManager,
        private readonly RefreshTokenGeneratorInterface $refreshTokenGenerator,
        private readonly RefreshTokenManagerInterface $refreshTokenManager,
        #[Autowire('%gesdinet_jwt_refresh_token.ttl%')]
        private readonly int $refreshTokenTtl,
    ) {}

    /**
     * Raises the session version and deletes the refresh tokens. The caller flushes the user.
     *
     * @return int the number of refresh tokens deleted
     */
    public function revoke(User $user): int
    {
        $user->bumpTokenVersion();

        // Refresh tokens are keyed by the user identifier, which is the email.
        return (int) $this->connection->executeStatement(
            'DELETE FROM refresh_token WHERE username = ?',
            [$user->getUserIdentifier()],
        );
    }

    /**
     * A fresh token pair for the session that made the change, so it is not signed out with the rest.
     * Call it after the user was flushed: the JWT carries the session version it reads here.
     *
     * @return array{token: string, refresh_token: string}
     */
    public function issue(User $user): array
    {
        $refreshToken = $this->refreshTokenGenerator->createForUserWithTtl($user, $this->refreshTokenTtl);
        $this->refreshTokenManager->save($refreshToken);

        return [
            'token' => $this->jwtManager->create($user),
            'refresh_token' => (string) $refreshToken->getRefreshToken(),
        ];
    }
}
