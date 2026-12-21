<?php

namespace App\Tests\Unit;

use App\Service\AppVersion\MobileLatestVersionResolver;
use PHPUnit\Framework\TestCase;

class MobileLatestVersionResolverTest extends TestCase
{
    private MobileLatestVersionResolver $r;

    protected function setUp(): void
    {
        $this->r = new MobileLatestVersionResolver();
    }

    public function testStoreVersionConfirmedByDevicesIsAdopted(): void
    {
        self::assertSame('1.5.2', $this->r->resolve('1.5.2', '1.5.2', '1.1.11', '1.0.0')['latest']);
    }

    public function testStoreLabelAheadOfBinaryIsNotTrusted(): void
    {
        // App Store Connect says 1.5.1 but every installed app reports 1.1.11
        $d = $this->r->resolve('1.5.1', '1.1.11', '1.1.2', '1.0.0');
        self::assertSame('1.1.11', $d['latest']);
        self::assertStringContainsString('waiting for a device on 1.5.1', $d['reason']);
    }

    public function testNewStoreVersionWaitsForFirstDevice(): void
    {
        self::assertNull($this->r->resolve('1.5.2', '1.1.11', '1.1.11', '1.0.0')['latest']);
        self::assertNull($this->r->resolve('1.5.2', null, '1.1.11', '1.0.0')['latest']);
    }

    public function testStoreVersionListedForADayIsAdoptedWithoutADeviceReport(): void
    {
        // Devices still on the previous release, nobody told to update yet.
        $d = $this->r->resolve('1.8.0', '1.7.0', '1.7.0', '1.0.0', false, 62.4);
        self::assertSame('1.8.0', $d['latest']);
        self::assertStringContainsString('for 62 h', $d['reason']);
        // No device active in the report window at all.
        self::assertSame('1.8.0', $this->r->resolve('1.8.0', null, '1.7.0', '1.0.0', false, 24.0)['latest']);
    }

    public function testStoreVersionListedForLessThanADayStillWaitsForADevice(): void
    {
        self::assertNull($this->r->resolve('1.8.0', '1.7.0', '1.7.0', '1.0.0', false, 23.9)['latest']);
        self::assertNull($this->r->resolve('1.8.0', null, '1.7.0', '1.0.0', false, 2.0)['latest']);
        // A release date the store did not give is not a day.
        self::assertNull($this->r->resolve('1.8.0', '1.7.0', '1.7.0', '1.0.0', false, null)['latest']);
    }

    public function testADayOldListingStillRespectsCurrentAndMinimum(): void
    {
        self::assertNull($this->r->resolve('1.8.0', '1.8.0', '1.8.0', '1.0.0', false, 500.0)['latest']);
        self::assertNull($this->r->resolve('1.8.0', '1.7.0', '1.7.0', '2.0.0', false, 500.0)['latest']);
        // A device ahead of the listing is the confirmed case, not the unconfirmed one.
        self::assertSame('store version confirmed by devices', $this->r->resolve('1.8.0', '1.8.1', '1.7.0', '1.0.0', false, 500.0)['reason']);
    }

    public function testPlayVersionIsAdoptedWithoutADeviceReport(): void
    {
        // No Android device has been active in the report window.
        $d = $this->r->resolve('1.7.0', null, '1.1.11', '1.0.0', true);
        self::assertSame('1.7.0', $d['latest']);
        self::assertSame('store version is the published binary', $d['reason']);

        // Devices still on the previous release do not hold the new one back.
        self::assertSame('1.7.0', $this->r->resolve('1.7.0', '1.6.3', '1.6.3', '1.0.0', true)['latest']);
    }

    public function testPlayVersionStillRespectsCurrentAndMinimum(): void
    {
        self::assertNull($this->r->resolve('1.7.0', null, '1.7.0', '1.0.0', true)['latest']);
        self::assertNull($this->r->resolve('1.6.0', null, '1.7.0', '1.0.0', true)['latest']);
        self::assertNull($this->r->resolve('1.7.0', null, '1.1.11', '2.0.0', true)['latest']);
        // A device ahead of a stale listing wins.
        self::assertSame('1.7.1', $this->r->resolve('1.7.0', '1.7.1', '1.7.0', '1.0.0', true)['latest']);
    }

    public function testNoChangeWhenAlreadyCurrent(): void
    {
        self::assertNull($this->r->resolve('1.1.11', '1.1.11', '1.1.11', '1.0.0')['latest']);
        self::assertNull($this->r->resolve('1.1.9', '1.1.9', '1.1.11', '1.0.0')['latest']);
    }

    public function testStoreUnavailableFallsBackToDevices(): void
    {
        self::assertSame('1.2.0', $this->r->resolve(null, '1.2.0', '1.1.11', '1.0.0')['latest']);
    }

    public function testNormalizeStripsBuildSuffixes(): void
    {
        self::assertSame('1.1.11', $this->r->normalize('1.1.11 (33)'));
        self::assertSame('1.5.0', $this->r->normalize('v1.5'));
        self::assertNull($this->r->normalize('latest'));
    }
}
