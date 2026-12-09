<?php

namespace App\Message\Anaf;

final readonly class CheckETransportStatusMessage
{
    public function __construct(
        public string $deliveryNoteId,
        public int $attempt = 0,
        /** The UIT from the upload answer, kept until the status call confirms it. */
        public ?string $uit = null,
    ) {
    }
}
