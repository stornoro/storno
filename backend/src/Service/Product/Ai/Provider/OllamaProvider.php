<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

/**
 * A local model through Ollama (POST {base}/api/chat, stream false, format json). A local model
 * can be slow, so the timeout is longer. The answer is message.content.
 */
final class OllamaProvider implements ProductAiProviderInterface
{
    private const TIMEOUT = 600.0;

    public function __construct(
        private readonly ProviderHttp $http,
        private readonly string $baseUrl,
        private readonly string $model,
    ) {
    }

    public function name(): string
    {
        return 'ollama (' . $this->model . ')';
    }

    public function complete(string $system, string $user): string
    {
        [$status, $data] = $this->http->postJson('ollama', rtrim($this->baseUrl, '/') . '/api/chat', ['content-type' => 'application/json'], [
            'model' => $this->model,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'stream' => false,
            'format' => 'json',
        ], self::TIMEOUT);
        if ($status !== 200) {
            throw new ProductAiProviderException(sprintf('ollama: HTTP %d %s', $status, ProviderHttp::errorText($data)));
        }
        if (($data['done_reason'] ?? null) === 'length') {
            throw new ProductAiProviderException('ollama: the answer was cut at the context length; send fewer products per batch');
        }
        $text = $data['message']['content'] ?? null;
        if (!is_string($text) || $text === '') {
            throw new ProductAiProviderException('ollama: the answer has no message content');
        }

        return $text;
    }
}
