<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ExchangeRateService;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The real ExchangeRateService over a scripted BNR yearly file, so tests exercise the rule that
 * picks the publication. Nothing else answers.
 */
final class FakeRates
{
    public static int $requests = 0;

    /** @param array<string, array<string, string>> $publications day => [currency => lei per unit] */
    public static function of(array $publications): ExchangeRateService
    {
        self::$requests = 0;
        $client = new MockHttpClient(static function (string $method, string $url) use ($publications): MockResponse {
            ++self::$requests;
            if (preg_match('/nbrfxrates(\d{4})\.xml/', $url, $m) !== 1) {
                return new MockResponse('', ['http_code' => 503]);
            }
            $cubes = '';
            foreach ($publications as $day => $rates) {
                if (str_starts_with($day, $m[1])) {
                    $cubes .= '<Cube date="' . $day . '">';
                    foreach ($rates as $currency => $rate) {
                        $cubes .= '<Rate currency="' . $currency . '">' . $rate . '</Rate>';
                    }
                    $cubes .= '</Cube>';
                }
            }

            return new MockResponse('<DataSet><Body>' . $cubes . '</Body></DataSet>');
        });
        $cache = new ArrayAdapter();

        return new ExchangeRateService($client, $cache, $cache, new NullLogger());
    }
}
