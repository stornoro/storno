<?php

namespace App\Message;

/**
 * One queued document email. The EmailLog row (status "queued") holds the recipient
 * and the document. Subject and body are null when the template or the default text applies.
 */
final class SendDocumentEmailMessage
{
    public function __construct(
        public readonly string $emailLogId,
        public readonly ?string $subject = null,
        public readonly ?string $body = null,
        public readonly ?string $templateId = null,
        public readonly int $attempt = 0,
    ) {}
}
