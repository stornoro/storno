<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

/**
 * Any API that speaks OpenAI chat completions (POST {base}/chat/completions). Asks for a JSON
 * object with response_format; when the server refuses that field with a 400, sends the request
 * once more without it. The answer is choices[0].message.content.
 */
final class OpenAiCompatibleProvider implements ProductAiProviderInterface
{
    public const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    public function __construct(
        private readonly ProviderHttp $http,
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly string $model,
    ) {
    }

    public function name(): string
    {
        return 'openai (' . $this->model . ')';
    }

    public function complete(string $system, string $user): string
    {
        $url = rtrim($this->baseUrl, '/') . '/chat/completions';
        $body = [
            'model' => $this->model,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'response_format' => ['type' => 'json_object'],
        ];
        $headers = ['authorization' => 'Bearer ' . $this->apiKey, 'content-type' => 'application/json'];

        [$status, $data] = $this->http->postJson('openai', $url, $headers, $body);
        if ($status === 400 && str_contains(strtolower(ProviderHttp::errorText($data)), 'response_format')) {
            unset($body['response_format']);
            [$status, $data] = $this->http->postJson('openai', $url, $headers, $body);
        }
        if ($status !== 200) {
            throw new ProductAiProviderException(sprintf('openai: HTTP %d %s', $status, ProviderHttp::errorText($data)));
        }
        $choice = $data['choices'][0] ?? [];
        if (($choice['finish_reason'] ?? null) === 'length') {
            throw new ProductAiProviderException('openai: the answer was cut at the token limit; send fewer products per batch');
        }
        $text = $choice['message']['content'] ?? null;
        if (!is_string($text) || $text === '') {
            throw new ProductAiProviderException('openai: the answer has no message content');
        }

        return $text;
    }
}
