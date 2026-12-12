<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Marketing\RegistrationAttribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RegistrationAttributionTest extends TestCase
{
    public function testUtmAndLandingAreKeptAndClickIdsAreNotStored(): void
    {
        $request = Request::create('/api/auth/register', 'POST', server: ['HTTP_REFERER' => 'https://app.storno.ro/register']);
        $payload = ['attribution' => [
            'fbc' => 'fb.1.1700000000000.AbC-123',
            'fbp' => 'fb.1.1700000000000.123456',
            'consent' => true,
            'utm' => ['utm_source' => 'facebook', 'utm_campaign' => 'tofu-gratuit', 'landing' => 'https://storno.ro/', 'junk' => 'x', 'utm_term' => "bad\nvalue"],
        ]];

        $attribution = RegistrationAttribution::fromRequest($request, $payload);
        self::assertSame('fb.1.1700000000000.AbC-123', $attribution['fbc']);
        self::assertSame(['utm_source' => 'facebook', 'utm_campaign' => 'tofu-gratuit', 'landing' => 'https://storno.ro/'], $attribution['utm']);

        $stored = RegistrationAttribution::forStorage($attribution);
        self::assertSame([
            'utm_source' => 'facebook',
            'utm_campaign' => 'tofu-gratuit',
            'landing' => 'https://storno.ro/',
            'meta_click' => true,
            'referrer' => 'https://app.storno.ro/register',
            'source_url' => 'https://app.storno.ro/register',
            'channel' => 'meta',
            'channel_group' => 'ads',
        ], $stored);
        self::assertArrayNotHasKey('fbc', $stored);
    }

    public function testWithoutConsentClickIdsAreDroppedButTheAdVisitIsKept(): void
    {
        $payload = ['attribution' => [
            'fbc' => 'fb.1.1700000000000.AbC-123',
            'fbp' => 'fb.1.1700000000000.123456',
            'utm' => ['utm_source' => 'facebook'],
        ]];

        $attribution = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), $payload);

        self::assertFalse($attribution['consent']);
        self::assertNull($attribution['fbc']);
        self::assertNull($attribution['fbp']);
        self::assertTrue(RegistrationAttribution::forStorage($attribution)['meta_click']);
    }

    public function testRawFbclidWithoutConsentIsNotTurnedIntoAClickId(): void
    {
        $attribution = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), ['attribution' => ['fbclid' => 'IwAR0abc']]);

        self::assertNull($attribution['fbc']);
        self::assertTrue($attribution['meta_click']);
    }

    public function testConsentCookieCountsAsConsent(): void
    {
        $request = Request::create('/api/auth/register', 'POST', cookies: ['cookie_consent' => 'accepted', '_fbp' => 'fb.1.1700000000000.123456']);

        $attribution = RegistrationAttribution::fromRequest($request, []);

        self::assertTrue($attribution['consent']);
        self::assertSame('fb.1.1700000000000.123456', $attribution['fbp']);
    }

    public function testDeclinedCookieIsNotConsent(): void
    {
        $request = Request::create('/api/auth/register', 'POST', cookies: ['cookie_consent' => 'declined', '_fbp' => 'fb.1.1700000000000.123456']);

        self::assertNull(RegistrationAttribution::fromRequest($request, [])['fbp']);
    }

    public function testOrganicSignupStoresNothing(): void
    {
        $attribution = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), []);
        self::assertNull(RegistrationAttribution::forStorage($attribution));
    }

    public function testFirstTouchIsStoredWithoutQueryStrings(): void
    {
        $payload = ['attribution' => ['first_touch' => [
            'landing' => 'https://storno.ro/ghid/migrare-de-la-alt-program',
            'referrer' => 'https://www.google.com/',
            'extra' => 'https://example.com/',
        ]]];
        $attribution = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), $payload);

        self::assertSame([
            'first_landing' => 'https://storno.ro/ghid/migrare-de-la-alt-program',
            'first_referrer' => 'https://www.google.com/',
            'channel' => 'google',
            'channel_group' => 'search',
        ], RegistrationAttribution::forStorage($attribution));

        $rejected = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), ['attribution' => ['first_touch' => [
            'landing' => 'https://storno.ro/?q=secret',
            'referrer' => 'javascript:alert(1)',
        ]]]);
        self::assertSame([], $rejected['first_touch']);
    }

    /** @dataProvider channels */
    public function testChannelOfASignup(array $stored, string $channel, string $group): void
    {
        self::assertSame([$channel, $group], RegistrationAttribution::channel($stored));
    }

    public static function channels(): iterable
    {
        yield 'chatgpt by utm' => [['utm_source' => 'chatgpt.com', 'referrer' => 'https://app.storno.ro/'], 'chatgpt', 'ai'];
        yield 'perplexity first touch' => [['first_referrer' => 'https://www.perplexity.ai/search/abc'], 'perplexity', 'ai'];
        yield 'claude first touch' => [['first_referrer' => 'https://claude.ai/chat/1'], 'claude', 'ai'];
        yield 'gemini wins over google' => [['first_referrer' => 'https://gemini.google.com/app'], 'gemini', 'ai'];
        yield 'copilot' => [['first_referrer' => 'https://copilot.microsoft.com/'], 'copilot', 'ai'];
        yield 'google search' => [['first_referrer' => 'https://www.google.ro/'], 'google', 'search'];
        yield 'bing search' => [['first_referrer' => 'https://www.bing.com/'], 'bing', 'search'];
        yield 'facebook post' => [['first_referrer' => 'https://l.facebook.com/'], 'facebook', 'social'];
        yield 'facebook ad' => [['first_referrer' => 'https://l.facebook.com/', 'meta_click' => true], 'facebook', 'ads'];
        yield 'meta ad without referrer' => [['meta_click' => true, 'referrer' => 'https://app.storno.ro/'], 'meta', 'ads'];
        yield 'mcp sign-in' => [['oauth_client' => 'storno-mcp', 'utm_source' => 'chatgpt.com'], 'oauth', 'oauth'];
        yield 'partner site' => [['first_referrer' => 'https://contabil-exemplu.ro/articol'], 'contabil-exemplu.ro', 'referral'];
        yield 'own site only' => [['referrer' => 'https://app.storno.ro/', 'first_landing' => 'https://storno.ro/'], 'direct', 'direct'];
    }

    public function testOauthClientIsKept(): void
    {
        $attribution = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), ['attribution' => ['oauth_client' => 'storno-mcp']]);
        self::assertSame(['oauth_client' => 'storno-mcp', 'channel' => 'oauth', 'channel_group' => 'oauth'], RegistrationAttribution::forStorage($attribution));
        $bad = RegistrationAttribution::fromRequest(Request::create('/api/auth/register', 'POST'), ['attribution' => ['oauth_client' => '<script>']]);
        self::assertNull($bad['oauth_client']);
    }
}
