<?php

namespace App\Tests\Unit;

use App\Util\EuCountry;
use PHPUnit\Framework\TestCase;

class EuCountryTest extends TestCase
{
    public function testGreeceIsAMemberUnderBothCodes(): void
    {
        self::assertTrue(EuCountry::isMember('GR'));
        self::assertTrue(EuCountry::isMember('EL'));
    }

    public function testMembersAndNonMembers(): void
    {
        foreach (['RO', 'DE', 'hr', ' PL '] as $country) {
            self::assertTrue(EuCountry::isMember($country), $country);
        }
        foreach (['CH', 'GB', 'XI', 'US', '', null] as $country) {
            self::assertFalse(EuCountry::isMember($country), (string) $country);
        }
    }
}
