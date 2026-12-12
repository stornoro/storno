<?php

namespace App\Event\Declaration;

use App\Entity\TaxDeclaration;
use Symfony\Contracts\EventDispatcher\Event;

class DeclarationRetryExhaustedEvent extends Event
{
    public const NAME = 'declaration.retry_exhausted';

    public function __construct(
        private readonly TaxDeclaration $declaration,
    ) {
    }

    public function getDeclaration(): TaxDeclaration
    {
        return $this->declaration;
    }
}
