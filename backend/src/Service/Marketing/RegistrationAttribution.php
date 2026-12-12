<?php

namespace App\Service\Marketing;

use Symfony\Component\HttpFoundation\Request;

/**
 * Pulls the Meta click identifiers out of a registration request.
 *
 * The frontend sends them in the JSON body under `attribution` (read from the
 * `_fbc` / `_fbp` cookies its attribution plugin sets on the parent domain);
 * cookies on the request itself are the fallback. Values are validated against
 * Meta's documented formats so nothing arbitrary is forwarded.
 *
 * Marketing consent comes from the cookie banner (`attribution.consent` in the
 * body, or the shared `cookie_consent` cookie). Without it the click ids are
 * dropped and the sign-up is not reported to Meta; whether the visitor came
 * from an ad is still kept on the account for our own reports.
 */
final class RegistrationAttribution
{
    private const FBC_PATTERN = '/^fb\.[0-9]\.\d{10,16}\.[A-Za-z0-9_\-]{1,512}$/';
    private const FBP_PATTERN = '/^fb\.[0-9]\.\d{10,16}\.\d{1,20}$/';

    private const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /** Host fragment → channel, checked in order. AI assistants first, since some live on search domains. */
    private const CHANNELS = [
        'chatgpt.com' => ['chatgpt', 'ai'], 'chat.openai.com' => ['chatgpt', 'ai'], 'openai.com' => ['chatgpt', 'ai'],
        'perplexity.ai' => ['perplexity', 'ai'], 'claude.ai' => ['claude', 'ai'], 'anthropic.com' => ['claude', 'ai'],
        'gemini.google.com' => ['gemini', 'ai'], 'bard.google.com' => ['gemini', 'ai'],
        'copilot.microsoft.com' => ['copilot', 'ai'], 'bing.com/chat' => ['copilot', 'ai'],
        'deepseek.com' => ['deepseek', 'ai'], 'grok.com' => ['grok', 'ai'], 'meta.ai' => ['meta_ai', 'ai'],
        'chat.mistral.ai' => ['mistral', 'ai'], 'you.com' => ['you', 'ai'], 'phind.com' => ['phind', 'ai'],
        'google.' => ['google', 'search'], 'bing.com' => ['bing', 'search'], 'duckduckgo.com' => ['duckduckgo', 'search'],
        'search.brave.com' => ['brave', 'search'], 'yahoo.' => ['yahoo', 'search'], 'yandex.' => ['yandex', 'search'], 'ecosia.org' => ['ecosia', 'search'],
        'facebook.com' => ['facebook', 'social'], 'fb.com' => ['facebook', 'social'], 'instagram.com' => ['instagram', 'social'],
        'linkedin.com' => ['linkedin', 'social'], 'lnkd.in' => ['linkedin', 'social'], 't.co' => ['x', 'social'], 'x.com' => ['x', 'social'],
        'twitter.com' => ['x', 'social'], 'youtube.com' => ['youtube', 'social'], 'tiktok.com' => ['tiktok', 'social'], 'reddit.com' => ['reddit', 'social'],
    ];

    /**
     * @return array{fbc: ?string, fbp: ?string, consent: bool, meta_click: bool, source_url: ?string, utm: array<string, string>, referrer: ?string, first_touch: array<string, string>, oauth_client: ?string}
     */
    public static function fromRequest(Request $request, array $payload): array
    {
        $attribution = is_array($payload['attribution'] ?? null) ? $payload['attribution'] : [];

        $fbc = self::pick($attribution['fbc'] ?? null, $request->cookies->get('_fbc'), self::FBC_PATTERN);
        $fbp = self::pick($attribution['fbp'] ?? null, $request->cookies->get('_fbp'), self::FBP_PATTERN);

        // A raw fbclid (ad click landing straight on the register page) is turned
        // into the fbc format Meta expects: fb.1.<ms timestamp>.<fbclid>.
        if ($fbc === null && is_string($attribution['fbclid'] ?? null) && preg_match('/^[A-Za-z0-9_\-]{1,512}$/', $attribution['fbclid'])) {
            $fbc = sprintf('fb.1.%d.%s', (int) (microtime(true) * 1000), $attribution['fbclid']);
        }

        $consent = ($attribution['consent'] ?? null) === true || $request->cookies->get('cookie_consent') === 'accepted';
        $metaClick = $fbc !== null;
        if (!$consent) {
            $fbc = null;
            $fbp = null;
        }

        $sourceUrl = null;
        foreach ([$attribution['source_url'] ?? null, $request->headers->get('Referer'), $request->headers->get('Origin')] as $candidate) {
            if (is_string($candidate) && preg_match('~^https?://[^\s]{1,2000}$~', $candidate)) {
                $sourceUrl = $candidate;
                break;
            }
        }

        // utm_* values stored by the landing's attribution plugin (first-party
        // cookie, forwarded in the payload). Whitelisted keys, short plain strings.
        $utm = [];
        $rawUtm = is_array($attribution['utm'] ?? null) ? $attribution['utm'] : [];
        foreach ([...self::UTM_KEYS, 'landing'] as $key) {
            $value = $rawUtm[$key] ?? null;
            if (is_string($value) && $value !== '' && mb_strlen($value) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $value)) {
                $utm[$key] = $value;
            }
        }

        $referrer = $request->headers->get('Referer');
        $referrer = is_string($referrer) && preg_match('~^https?://[^\s]{1,2000}$~', $referrer) ? $referrer : null;

        // First touch from the `storno_ft` cookie: the outside page that sent the
        // visitor and the first page they opened. URLs without a query string.
        $firstTouch = [];
        $rawTouch = is_array($attribution['first_touch'] ?? null) ? $attribution['first_touch'] : [];
        foreach (['landing', 'referrer'] as $key) {
            $value = $rawTouch[$key] ?? null;
            if (is_string($value) && mb_strlen($value) <= 200 && preg_match('~^https?://[^\s?#]+$~', $value)) {
                $firstTouch[$key] = $value;
            }
        }

        // The OAuth client that sent a visitor through sign-in (the hosted MCP server, a partner app).
        $oauthClient = is_string($attribution['oauth_client'] ?? null) && preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $attribution['oauth_client'])
            ? $attribution['oauth_client'] : null;

        return ['fbc' => $fbc, 'fbp' => $fbp, 'consent' => $consent, 'meta_click' => $metaClick, 'source_url' => $sourceUrl, 'utm' => $utm, 'referrer' => $referrer, 'first_touch' => $firstTouch, 'oauth_client' => $oauthClient];
    }

    /**
     * What gets stored on the account: no raw click ids, only whether an ad
     * click preceded the sign-up, plus the utm parameters and the landing page.
     *
     * @param array{fbc: ?string, fbp: ?string, consent?: bool, meta_click?: bool, source_url: ?string, utm: array<string, string>, referrer: ?string, first_touch?: array<string, string>} $attribution
     * @return array<string, mixed>|null null when nothing is known (organic, direct)
     */
    public static function forStorage(array $attribution): ?array
    {
        $stored = $attribution['utm'];
        if (($attribution['meta_click'] ?? false) || ($attribution['fbc'] ?? null) !== null) {
            $stored['meta_click'] = true;
        }
        if ($attribution['referrer'] !== null) {
            $stored['referrer'] = $attribution['referrer'];
        }
        if ($attribution['source_url'] !== null) {
            $stored['source_url'] = $attribution['source_url'];
        }
        foreach ($attribution['first_touch'] ?? [] as $key => $value) {
            $stored['first_' . $key] = $value;
        }
        if (($attribution['oauth_client'] ?? null) !== null) {
            $stored['oauth_client'] = $attribution['oauth_client'];
        }

        if ($stored === []) {
            return null;
        }
        [$stored['channel'], $stored['channel_group']] = self::channel($stored);

        return $stored;
    }

    /**
     * Where the sign-up came from, for reports: [channel, group]. The group is one of ai, search,
     * social, ads, oauth, referral, direct. The outside page of the first visit wins over the
     * utm_source, which wins over the referrer of the sign-up request (usually our own site).
     *
     * @param array<string, mixed> $stored
     *
     * @return array{0: string, 1: string}
     */
    public static function channel(array $stored): array
    {
        if (isset($stored['oauth_client'])) {
            return ['oauth', 'oauth'];
        }
        foreach ([$stored['first_referrer'] ?? null, $stored['utm_source'] ?? null] as $hint) {
            if (is_string($hint) && ($match = self::matchHost($hint)) !== null) {
                // a paid click from a social network is an ad, not a post
                return $match[1] === 'social' && (($stored['meta_click'] ?? false) || in_array(strtolower((string) ($stored['utm_medium'] ?? '')), ['cpc', 'paid', 'paid_social', 'ads'], true))
                    ? [$match[0], 'ads'] : $match;
            }
        }
        if (($stored['meta_click'] ?? false) === true || isset($stored['utm_term']) && preg_match('/^\d{12,20}$/', (string) $stored['utm_term'])) {
            return ['meta', 'ads'];
        }
        if (is_string($stored['first_referrer'] ?? null)) {
            return [(string) parse_url($stored['first_referrer'], PHP_URL_HOST), 'referral'];
        }
        if (is_string($stored['utm_source'] ?? null)) {
            return [strtolower($stored['utm_source']), 'referral'];
        }

        return ['direct', 'direct'];
    }

    /** @return array{0: string, 1: string}|null */
    private static function matchHost(string $value): ?array
    {
        $value = strtolower($value);
        $host = (string) (parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_HOST) ?? '');
        $hostPath = $host . (string) (parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_PATH) ?? '');
        if ($host === '' || str_ends_with($host, 'storno.ro')) {
            return null;
        }
        foreach (self::CHANNELS as $fragment => $channel) {
            $hit = str_contains($fragment, '/') ? str_starts_with($hostPath, $fragment) || str_contains($hostPath, '.' . $fragment)
                : ($host === $fragment || str_ends_with($host, '.' . $fragment) || (str_ends_with($fragment, '.') && (str_starts_with($host, $fragment) || str_contains($host, '.' . $fragment))));
            if ($hit) {
                return $channel;
            }
        }

        return null;
    }

    private static function pick(mixed $fromPayload, ?string $fromCookie, string $pattern): ?string
    {
        foreach ([$fromPayload, $fromCookie] as $value) {
            if (is_string($value) && preg_match($pattern, $value)) {
                return $value;
            }
        }

        return null;
    }
}
