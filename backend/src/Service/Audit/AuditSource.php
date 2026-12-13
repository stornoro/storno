<?php

declare(strict_types=1);

namespace App\Service\Audit;

use App\Entity\ApiToken;
use App\Entity\OAuth2AccessToken;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where an audited change came from: the web app, the mobile apps, an AI
 * assistant over MCP, an OAuth app, an API key, the Stripe app or the system.
 *
 * Stored on the audit row as "kind" or "kind:detail" (the OAuth client or the
 * API key name), at most 100 characters. Rows written before the column
 * existed are classified from their user agent instead.
 */
final class AuditSource
{
    public const KINDS = ['web', 'ios', 'android', 'mcp', 'oauth', 'api_key', 'stripe_app', 'system', 'unknown'];

    public static function fromRequest(?Request $request, bool $authenticated): string
    {
        if ($request === null) {
            return 'system';
        }
        if ($request->attributes->has('_stripe_app_token')) {
            return 'stripe_app';
        }
        if (!$authenticated) {
            return 'system';
        }

        $userAgent = (string) $request->headers->get('User-Agent', '');
        $viaNode = self::isNodeClient($userAgent);

        $oauth = $request->attributes->get('_oauth2_access_token');
        if ($oauth instanceof OAuth2AccessToken) {
            $client = $oauth->getClient()?->getName();

            return self::compose($viaNode ? 'mcp' : 'oauth', $client);
        }

        $apiToken = $request->attributes->get('_api_token');
        if ($apiToken instanceof ApiToken) {
            return self::compose($viaNode ? 'mcp' : 'api_key', $apiToken->getName());
        }

        return self::fromUserAgent($userAgent);
    }

    /** Best guess from the user agent alone, for a session login or an old row. */
    public static function fromUserAgent(?string $userAgent): string
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return 'unknown';
        }
        if (str_starts_with($ua, 'system:') || str_starts_with($ua, 'Symfony HttpClient')) {
            return 'system';
        }
        if (self::isNodeClient($ua)) {
            return 'mcp';
        }
        if (preg_match('~^Stornoro/\d+ CFNetwork~', $ua)) {
            return 'ios';
        }
        if (str_starts_with($ua, 'okhttp/') || str_contains($ua, 'Stornoro') && str_contains($ua, 'Android')) {
            return 'android';
        }
        if (str_starts_with($ua, 'Mozilla/')) {
            return 'web';
        }

        return 'api_key';
    }

    /**
     * @return array{kind: string, detail: ?string}
     */
    public static function describe(?string $source): array
    {
        $source = (string) $source;
        [$kind, $detail] = array_pad(explode(':', $source, 2), 2, null);
        if (!in_array($kind, self::KINDS, true)) {
            return ['kind' => 'unknown', 'detail' => null];
        }

        return ['kind' => $kind, 'detail' => $detail !== null && $detail !== '' ? $detail : null];
    }

    private static function isNodeClient(string $userAgent): bool
    {
        return $userAgent === 'node' || str_starts_with($userAgent, 'node-fetch') || str_starts_with($userAgent, 'undici') || str_starts_with($userAgent, 'storno-cli');
    }

    private static function compose(string $kind, ?string $detail): string
    {
        $detail = $detail !== null ? trim(preg_replace('/[\x00-\x1f\x7f]/', '', $detail) ?? '') : '';

        return mb_substr($detail === '' ? $kind : $kind . ':' . $detail, 0, 100);
    }
}
