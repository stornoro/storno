<?php

namespace App\Http;

use Psr\Log\LoggerInterface;

/**
 * The text of a caught exception that is safe to put in an API response.
 *
 * Messages written for the user (a refused invoice transition, an answer from ANAF, a Stripe
 * decline) pass through unchanged. Exceptions raised by the infrastructure carry SQL, file paths,
 * host names or command lines; those are logged in full and the caller gets a fixed sentence.
 */
final class SafeError
{
    public const GENERIC = 'An internal error occurred. Please try again.';

    private const INTERNAL = [
        \Error::class,
        \ErrorException::class,
        \PDOException::class,
        \Doctrine\DBAL\Exception::class,
        \Doctrine\ORM\Exception\ORMException::class,
        \Doctrine\Persistence\Mapping\MappingException::class,
        \Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface::class,
        \Symfony\Component\Process\Exception\ExceptionInterface::class,
        \League\Flysystem\FilesystemException::class,
        \Twig\Error\Error::class,
    ];

    /** @var (\Closure(): ?LoggerInterface)|null */
    private static ?\Closure $logger = null;

    /** @param \Closure(): ?LoggerInterface $logger resolved on first use, so booting the kernel builds no logger */
    public static function setLogger(\Closure $logger): void
    {
        self::$logger = $logger;
    }

    public static function message(\Throwable $e, string $fallback = self::GENERIC): string
    {
        if (!self::isInternal($e)) {
            return $e->getMessage();
        }

        try {
            (self::$logger ? (self::$logger)() : null)?->error('Internal error hidden from an API response: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
        } catch (\Throwable) {
            // Logging must never turn a handled error into an unhandled one.
        }

        return $fallback;
    }

    public static function isInternal(\Throwable $e): bool
    {
        foreach (self::INTERNAL as $type) {
            if ($e instanceof $type) {
                return true;
            }
        }

        return false;
    }
}
