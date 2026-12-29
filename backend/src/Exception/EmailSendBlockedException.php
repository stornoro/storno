<?php

namespace App\Exception;

/**
 * Thrown by OutboundEmailGuard when a document email must not be sent
 * (plan restriction, rate limit, recipient cap, or blocked content).
 */
class EmailSendBlockedException extends \RuntimeException
{
    public const CODE_PLAN_LIMIT = 'PLAN_LIMIT';
    public const CODE_RATE_LIMIT = 'EMAIL_RATE_LIMIT';
    public const CODE_DAILY_LIMIT = 'EMAIL_DAILY_LIMIT';
    public const CODE_TOO_MANY_RECIPIENTS = 'EMAIL_TOO_MANY_RECIPIENTS';
    public const CODE_CONTENT_BLOCKED = 'EMAIL_CONTENT_BLOCKED';
    public const CODE_RECIPIENT_NOT_CLIENT = 'EMAIL_RECIPIENT_NOT_CLIENT';
    public const CODE_RECIPIENT_SUPPRESSED = 'EMAIL_RECIPIENT_SUPPRESSED';
    public const CODE_RECIPIENT_UNSUBSCRIBED = 'EMAIL_RECIPIENT_UNSUBSCRIBED';
    public const CODE_SENDING_PAUSED = 'EMAIL_SENDING_PAUSED';

    /** Blocks that hold for the whole organization, so a batch can stop at the first one. */
    public const ORGANIZATION_WIDE = [
        self::CODE_PLAN_LIMIT,
        self::CODE_DAILY_LIMIT,
        self::CODE_SENDING_PAUSED,
    ];

    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public function isOrganizationWide(): bool
    {
        return \in_array($this->errorCode, self::ORGANIZATION_WIDE, true);
    }
}
