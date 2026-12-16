<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

/**
 * One model API. complete() sends a system prompt and a user message and returns the text of the
 * answer, which the caller validates with ProductAiContract.
 */
interface ProductAiProviderInterface
{
    /** Provider and model, for the startup line and the logs. */
    public function name(): string;

    /** @throws ProductAiProviderException when the call fails or the answer has no text */
    public function complete(string $system, string $user): string;
}
