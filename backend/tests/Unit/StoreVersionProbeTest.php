<?php

namespace App\Tests\Unit;

use App\Service\AppVersion\StoreVersionProbe;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class StoreVersionProbeTest extends TestCase
{
    public function testEveryItunesLookupUsesAUrlAppleHasNotCached(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse(json_encode(['resultCount' => 1, 'results' => [['version' => '1.7.0']]]));
        });
        $probe = new StoreVersionProbe($client, new NullLogger());

        self::assertSame('1.7.0', $probe->iosVersion());
        self::assertSame('1.7.0', $probe->iosVersion());

        self::assertCount(2, $urls);
        self::assertNotSame($urls[0], $urls[1]);
        foreach ($urls as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('com.storno.app', $query['bundleId']);
            self::assertSame('ro', $query['country']);
            self::assertNotSame('', $query['_'] ?? '');
        }
    }

    public function testHighestListedVersionWinsAndGarbageIsIgnored(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['results' => [
            ['version' => '1.6.3'],
            ['version' => 'beta'],
            ['version' => '1.7.0'],
            ['trackName' => 'no version here'],
        ]])));

        self::assertSame('1.7.0', (new StoreVersionProbe($client, new NullLogger()))->iosVersion());
    }

    public function testListingCarriesTheReleaseDateOfTheHighestVersion(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode(['results' => [
            ['version' => '1.7.0', 'currentVersionReleaseDate' => '2026-12-11T08:00:00Z'],
            ['version' => '1.8.0', 'currentVersionReleaseDate' => '2026-12-18T19:30:00Z'],
        ]])));
        $listing = (new StoreVersionProbe($client, new NullLogger()))->iosListing();

        self::assertSame('1.8.0', $listing['version']);
        self::assertSame('2026-12-18T19:30:00+00:00', $listing['releasedAt']->format(DATE_ATOM));
    }

    public function testListingWithoutAUsableReleaseDateStillGivesTheVersion(): void
    {
        foreach ([['version' => '1.8.0'], ['version' => '1.8.0', 'currentVersionReleaseDate' => 'soon']] as $result) {
            $client = new MockHttpClient(new MockResponse(json_encode(['results' => [$result]])));
            $listing = (new StoreVersionProbe($client, new NullLogger()))->iosListing();
            self::assertSame('1.8.0', $listing['version']);
            self::assertNull($listing['releasedAt']);
        }
    }

    public function testEmptyOrFailedLookupGivesNoVersion(): void
    {
        self::assertNull((new StoreVersionProbe(new MockHttpClient(new MockResponse('{"resultCount":0,"results":[]}')), new NullLogger()))->iosVersion());
        self::assertNull((new StoreVersionProbe(new MockHttpClient(new MockResponse('not json')), new NullLogger()))->iosVersion());
    }
}
