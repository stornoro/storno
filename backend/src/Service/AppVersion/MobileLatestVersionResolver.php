<?php

declare(strict_types=1);

namespace App\Service\AppVersion;

/**
 * Decides which version the mobile update gate should advertise as "latest".
 *
 * The store listing alone is not trustworthy: App Store Connect lets the
 * marketing version differ from what the binary reports about itself
 * (Constants.expoConfig.version), and advertising a version no installed
 * app can ever reach would nag fully-updated users forever. So the store
 * version is only accepted once at least one real device has reported it
 * through telemetry; until then the highest reported version wins.
 *
 * That holds for the App Store only. On Google Play the listed version is the
 * versionName of the published binary, so it needs no device to confirm it.
 * Waiting for one meant a platform with no recently active device never
 * advertised a new release at all.
 *
 * The same happened on iOS with every release: nobody on the old version was
 * told to update, so nobody installed the new one, so no device ever
 * confirmed it. A version the App Store has listed for a full day without a
 * device report is therefore adopted unconfirmed.
 */
final class MobileLatestVersionResolver
{
    /** How long the App Store may list a version no device has reported before it is adopted anyway. */
    public const UNCONFIRMED_AFTER_HOURS = 24;

    /**
     * @param ?float $storeListedHours hours since the store released its version, null when unknown
     *
     * @return array{latest: ?string, reason: string}
     */
    public function resolve(?string $storeVersion, ?string $highestReportedVersion, string $effectiveLatest, string $effectiveMin, bool $storeIsBinaryVersion = false, ?float $storeListedHours = null): array
    {
        $store = $this->normalize($storeVersion);
        $reported = $this->normalize($highestReportedVersion);
        $current = $this->normalize($effectiveLatest) ?? '0.0.0';
        $min = $this->normalize($effectiveMin) ?? '0.0.0';

        if ($store === null && $reported === null) {
            return ['latest' => null, 'reason' => 'no store version and no device reports'];
        }

        $candidate = $store;
        $reason = 'store version confirmed by devices';
        if ($store !== null && $storeIsBinaryVersion) {
            $reason = 'store version is the published binary';
            if ($reported !== null && version_compare($reported, $store, '>')) {
                // A device already runs something newer than the listing shows (staged rollout, stale listing).
                $candidate = $reported;
                $reason = 'a device reports a version newer than the store listing';
            }
        } elseif ($store !== null && $storeListedHours !== null && $storeListedHours >= self::UNCONFIRMED_AFTER_HOURS && ($reported === null || version_compare($reported, $store, '<'))) {
            $reason = sprintf('store has listed %s for %d h and no device has reported it; adopted unconfirmed', $store, (int) $storeListedHours);
        } elseif ($store !== null && $reported !== null && version_compare($reported, $store, '<')) {
            $candidate = $reported;
            $reason = sprintf('store lists %s but the newest installed binary reports %s; waiting for a device on %s', $store, $reported, $store);
        } elseif ($store === null) {
            $candidate = $reported;
            $reason = 'store unavailable, using the highest device-reported version';
        } elseif ($reported === null) {
            // Store is newer than anything ever reported: not yet proven by a device.
            return ['latest' => null, 'reason' => sprintf('store lists %s but no device has reported it yet', $store)];
        }

        if ($candidate === null || version_compare($candidate, $current, '<=')) {
            return ['latest' => null, 'reason' => sprintf('effective latest %s already up to date (%s)', $current, $reason)];
        }
        if (version_compare($candidate, $min, '<')) {
            return ['latest' => null, 'reason' => sprintf('candidate %s is below the minimum supported %s', $candidate, $min)];
        }

        return ['latest' => $candidate, 'reason' => $reason];
    }

    public function normalize(?string $version): ?string
    {
        if ($version === null) {
            return null;
        }
        $v = trim($version);
        if (preg_match('/(\d+)\.(\d+)(?:\.(\d+))?/', $v, $m)) {
            return sprintf('%d.%d.%d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
        }

        return null;
    }
}
