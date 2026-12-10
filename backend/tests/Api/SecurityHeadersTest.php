<?php

namespace App\Tests\Api;

class SecurityHeadersTest extends ApiTestCase
{
    public function testJsonResponsesCarryTheHeaders(): void
    {
        $this->client->request('POST', '/api/auth', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'email' => 'admin@localhost.com',
            'password' => 'wrong-password',
        ]));

        $headers = $this->client->getResponse()->headers;
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $headers->get('Referrer-Policy'));
        $this->assertSame('DENY', $headers->get('X-Frame-Options'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $headers->get('Content-Security-Policy'));
        $this->assertFalse($headers->has('Strict-Transport-Security'), 'no HSTS over plain HTTP');
    }

    public function testHstsIsSentOverTls(): void
    {
        $this->client->request('POST', '/api/auth', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTPS' => 'on'], json_encode([
            'email' => 'admin@localhost.com',
            'password' => 'wrong-password',
        ]));

        $this->assertSame('max-age=31536000', $this->client->getResponse()->headers->get('Strict-Transport-Security'));
    }
}
