<?php

declare(strict_types=1);

namespace App\Service\Product\Ai\Provider;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Posts JSON to a model API with a timeout, and tries once more after a short wait when the
 * answer is 429, a 5xx or a network error. Logs the provider, the URL and the status, never the
 * headers (they carry the key) or the body (it carries the prompt).
 */
final class ProviderHttp
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        private readonly float $retryWait = 2.0,
        private readonly float $timeout = 120.0,
    ) {
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: array<mixed>} status code and decoded body ([] when it is not JSON)
     */
    public function postJson(string $provider, string $url, array $headers, array $body, ?float $timeout = null): array
    {
        $timeout ??= $this->timeout;
        for ($attempt = 1; ; ++$attempt) {
            $started = microtime(true);
            try {
                $response = $this->http->request('POST', $url, [
                    'headers' => $headers,
                    'json' => $body,
                    'timeout' => $timeout,
                    'max_duration' => $timeout * 2,
                ]);
                $status = $response->getStatusCode();
                try {
                    $data = $response->toArray(false);
                } catch (DecodingExceptionInterface) {
                    $data = [];
                }
            } catch (TransportExceptionInterface $e) {
                if ($attempt === 1) {
                    $this->logger->warning('Product AI request failed, trying once more.', ['provider' => $provider, 'url' => $url, 'error' => $e->getMessage()]);
                    $this->wait(null);
                    continue;
                }
                throw new ProductAiProviderException(sprintf('%s: the request failed: %s', $provider, $e->getMessage()), 0, $e);
            }

            $this->logger->info('Product AI request.', ['provider' => $provider, 'url' => $url, 'status' => $status, 'seconds' => round(microtime(true) - $started, 1)]);
            if ($attempt === 1 && ($status === 429 || $status >= 500)) {
                $this->wait($response->getHeaders(false)['retry-after'][0] ?? null);
                continue;
            }

            return [$status, $data];
        }
    }

    /** The error text an API put in its answer, cut short. */
    public static function errorText(array $data): string
    {
        $error = $data['error'] ?? null;
        $text = is_array($error) ? (string) ($error['message'] ?? json_encode($error)) : (string) ($error ?? '');

        return mb_substr($text, 0, 300);
    }

    private function wait(?string $retryAfter): void
    {
        $seconds = $this->retryWait;
        if ($retryAfter !== null && is_numeric($retryAfter)) {
            $seconds = min(10.0, max($seconds, (float) $retryAfter));
        }
        if ($seconds > 0) {
            usleep((int) ($seconds * 1_000_000));
        }
    }
}
