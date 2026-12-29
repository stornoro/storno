<?php

namespace App\Exception;

/**
 * The mail server refused or dropped a document email that had passed every check.
 * A queued email is tried again after this one, unlike after an EmailSendBlockedException.
 */
class EmailDeliveryFailedException extends \RuntimeException
{
}
