<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

/** A model call that failed, or a provider set up wrong. The message never holds the key or the prompt. */
final class ProductAiProviderException extends \RuntimeException
{
}
