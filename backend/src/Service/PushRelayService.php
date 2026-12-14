<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class PushRelayService
{
    /**
     * Stable error prefix returned when FCM signals the device token is no
     * longer valid (uninstalled app, regenerated token, etc.). The handler
     * uses this to delete the dead UserDevice row so we stop hammering it
     * on every notification.
     */
    public const ERROR_TOKEN_UNREGISTERED = 'relay_token_unregistered';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $pushRelayUrl = '',
        private readonly string $pushRelaySecret = '',
    ) {}

    public function isEnabled(): bool
    {
        return $this->pushRelayUrl !== '';
    }

    /**
     * Send a push notification through the relay.
     *
     * Returns null on success, or a short error string when the relay rejected the
     * request or the call itself blew up. The caller persists this on the
     * `Notification` row so users / support can debug why a push didn't arrive.
     */
    public function send(string $token, string $title, string $body, array $data = [], ?int $badge = null, bool $silent = false): ?string
    {
        if (!$this->isEnabled()) {
            return 'relay_disabled';
        }

        try {
            // Silent (background) push — used to refresh the iOS app icon
            // badge without showing a banner. APNs needs `content-available`
            // and the `background` push-type header; omitting `notification`
            // prevents iOS from rendering an empty banner.
            if ($silent) {
                $payload = [
                    'token' => $token,
                    'data' => !empty($data) ? self::stringifyData($data) : new \stdClass(),
                    'apns' => [
                        'headers' => [
                            'apns-push-type' => 'background',
                            'apns-priority' => '5',
                        ],
                        'payload' => [
                            'aps' => [
                                'content-available' => 1,
                                'badge' => $badge ?? 0,
                            ],
                        ],
                    ],
                ];
            } else {
                $aps = ['sound' => 'default'];
                if ($badge !== null) {
                    $aps['badge'] = $badge;
                }

                $payload = [
                    'token' => $token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => !empty($data) ? self::stringifyData($data) : new \stdClass(),
                    'android' => [
                        'priority' => 'high',
                    ],
                    'apns' => [
                        'payload' => [
                            'aps' => $aps,
                        ],
                    ],
                ];
            }

            $options = [
                'json' => $payload,
                'timeout' => 10,
                'max_duration' => 15,
            ];
            // Authenticate against the relay; an empty secret (legacy / dev
            // setups) leaves the header out so the relay can decide to refuse.
            if ($this->pushRelaySecret !== '') {
                $options['headers'] = ['Authorization' => 'Bearer ' . $this->pushRelaySecret];
            }

            $response = $this->httpClient->request('POST', rtrim($this->pushRelayUrl, '/') . '/api/v1/push/send', $options);

            $statusCode = $response->getStatusCode();
            if ($statusCode >= 400) {
                $body = $response->getContent(false);
                $this->logger->error('Push relay returned error.', [
                    'status' => $statusCode,
                    'body' => $body,
                ]);
                if (self::isDeadTokenResponse($body)) {
                    return self::ERROR_TOKEN_UNREGISTERED;
                }
                return sprintf('relay_%d: %s', $statusCode, mb_substr($body, 0, 200));
            }

            return null;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to send push notification via relay.', [
                'error' => $e->getMessage(),
            ]);
            return mb_substr($e->getMessage(), 0, 200);
        }
    }

    /**
     * True when the relay's error body indicates FCM rejected the token as
     * permanently dead (app uninstalled, token rotated, project mismatch).
     * The signal lives at error.details[].errorCode === "UNREGISTERED" in
     * the modern v1 response, or as the literal "NotRegistered" string in
     * legacy responses. Substring match against the raw body keeps this
     * robust to relay wrapping the FCM error inside its own JSON envelope.
     */
    private static function isDeadTokenResponse(string $body): bool
    {
        // The relay wraps FCM's answer as a JSON string in `detail`, and FCM
        // pretty-prints it, so a substring match on the raw body misses the
        // escaped quotes and the space after each colon. Decode both layers
        // and look for the code as an exact value.
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return str_contains($body, '"UNREGISTERED"') || str_contains($body, '"NotRegistered"');
        }

        if (is_string($decoded['detail'] ?? null)) {
            $detail = json_decode($decoded['detail'], true);
            if (is_array($detail)) {
                $decoded['detail'] = $detail;
            }
        }

        $dead = false;
        array_walk_recursive($decoded, static function (mixed $value) use (&$dead): void {
            if ($value === 'UNREGISTERED' || $value === 'NotRegistered') {
                $dead = true;
            }
        });

        return $dead;
    }

    /**
     * Flatten a notification data payload into a string-only map.
     *
     * FCM requires every value in `data` to be a string. Nested arrays/objects
     * (e.g. messageParams, errors list) would otherwise throw
     * "Array to string conversion" when passed to strval(). Encode them as JSON
     * so the mobile client can JSON.parse the value back into an object.
     *
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    public static function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $out[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            } elseif (is_bool($value)) {
                $out[$key] = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $out[$key] = '';
            } else {
                $out[$key] = (string) $value;
            }
        }
        return $out;
    }
}
