<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ApiToken;
use App\Entity\OAuth2AccessToken;
use App\Entity\OAuth2Client;
use App\Service\Audit\AuditSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class AuditSourceTest extends TestCase
{
    public function testBrowserSessionIsWeb(): void
    {
        $request = Request::create('/api/v1/invoices', 'POST', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 [FB_IAB/FB4A;FBAV/588.0.0.42.55;]']);

        self::assertSame('web', AuditSource::fromRequest($request, true));
    }

    public function testMobileAppsAreRecognisedByUserAgent(): void
    {
        self::assertSame('ios', AuditSource::fromUserAgent('Stornoro/59 CFNetwork/3896.200.61 Darwin/27.2.0'));
        self::assertSame('android', AuditSource::fromUserAgent('okhttp/4.12.0'));
    }

    public function testOauthTokenFromNodeIsMcpWithTheClientName(): void
    {
        $request = Request::create('/api/v1/invoices', 'POST', server: ['HTTP_USER_AGENT' => 'node']);
        $request->attributes->set('_oauth2_access_token', $this->oauthToken('Claude'));

        self::assertSame('mcp:Claude', AuditSource::fromRequest($request, true));
    }

    public function testOauthTokenFromAnotherClientIsAnOauthApp(): void
    {
        $request = Request::create('/api/v1/invoices', 'POST', server: ['HTTP_USER_AGENT' => 'ManagerMeditatii/1.0 (integration)']);
        $request->attributes->set('_oauth2_access_token', $this->oauthToken('Manager Meditatii'));

        self::assertSame('oauth:Manager Meditatii', AuditSource::fromRequest($request, true));
    }

    public function testApiKey(): void
    {
        $token = $this->createMock(ApiToken::class);
        $token->method('getName')->willReturn('Laptop');

        $request = Request::create('/api/v1/invoices', 'POST', server: ['HTTP_USER_AGENT' => 'curl/8.4.0']);
        $request->attributes->set('_api_token', $token);
        self::assertSame('api_key:Laptop', AuditSource::fromRequest($request, true));

        $request->headers->set('User-Agent', 'node');
        self::assertSame('mcp:Laptop', AuditSource::fromRequest($request, true));
    }

    public function testNoUserOrNoRequestIsSystem(): void
    {
        self::assertSame('system', AuditSource::fromRequest(null, false));
        self::assertSame('system', AuditSource::fromRequest(Request::create('/webhook/stripe', 'POST'), false));
        self::assertSame('system', AuditSource::fromUserAgent('system:cli:messenger:consume'));
    }

    public function testDescribeSplitsKindAndDetailAndRejectsUnknownKinds(): void
    {
        self::assertSame(['kind' => 'mcp', 'detail' => 'Claude'], AuditSource::describe('mcp:Claude'));
        self::assertSame(['kind' => 'web', 'detail' => null], AuditSource::describe('web'));
        self::assertSame(['kind' => 'unknown', 'detail' => null], AuditSource::describe('<script>'));
        self::assertSame(['kind' => 'unknown', 'detail' => null], AuditSource::describe(null));
    }

    private function oauthToken(string $clientName): OAuth2AccessToken
    {
        $client = $this->createMock(OAuth2Client::class);
        $client->method('getName')->willReturn($clientName);
        $token = $this->createMock(OAuth2AccessToken::class);
        $token->method('getClient')->willReturn($client);

        return $token;
    }
}
