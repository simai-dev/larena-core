<?php

declare(strict_types=1);

namespace Larena\Core\Assets;

use JsonException;

/**
 * The two records that name the active SIMAI Framework bundle (`sf-active.json`, `sf-route-receipt.json`) live under
 * `storage/app/larena/core-assets/`, which a release-based deploy shares between releases, while the bundle itself is
 * in the release's own `public/larena/assets/sf/<bundle>/`. A release build carries the records of its bundle in
 * `resources/server-release/`; on boot they are put in place when they differ: after an update to a release with
 * another bundle, after a rollback, and on the first start of a release unpacked without the installer.
 *
 * Nothing is written unless the carried state is an activation state whose bundle is present in this release's
 * public directory with its marker; the receipt goes first, since readers compare the active record with it.
 * Replaces the temporary step of larena-server-update (ReleaseAssetRecords) and larena/env.
 */
final class ReleaseAssetRecords
{
    public const RELEASE_DIRECTORY = 'resources/server-release';
    public const STORAGE_DIRECTORY = 'app/larena/core-assets';
    public const BUNDLE_DIRECTORY = 'larena/assets/sf';
    private const ACTIVE = 'sf-active.json';
    private const RECEIPT = 'sf-route-receipt.json';
    private const MAX_BYTES = 4_194_304;

    /**
     * @return 'absent'|'current'|'placed'|'refused'
     */
    public static function sync(string $releaseDirectory, string $storageDirectory, string $publicDirectory): string
    {
        $active = self::read($releaseDirectory . '/' . self::ACTIVE);
        $receipt = self::read($releaseDirectory . '/' . self::RECEIPT);
        if ($active === null || $receipt === null) {
            return 'absent';
        }
        if (self::read($storageDirectory . '/' . self::ACTIVE) === $active
            && self::read($storageDirectory . '/' . self::RECEIPT) === $receipt) {
            return 'current';
        }
        if (!self::bundlePresent($active, $publicDirectory)) {
            return 'refused';
        }
        if (is_link($storageDirectory)
            || (!is_dir($storageDirectory) && !@mkdir($storageDirectory, 0775, true) && !is_dir($storageDirectory))) {
            return 'refused';
        }
        foreach ([self::RECEIPT => $receipt, self::ACTIVE => $active] as $record => $bytes) {
            $target = $storageDirectory . '/' . $record;
            $temporary = $target . '.tmp-' . bin2hex(random_bytes(6));
            if (is_link($target)
                || @file_put_contents($temporary, $bytes) !== strlen($bytes)
                || !@rename($temporary, $target)) {
                @unlink($temporary);

                return 'refused';
            }
        }

        return 'placed';
    }

    private static function bundlePresent(string $active, string $publicDirectory): bool
    {
        try {
            $state = json_decode($active, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (!is_array($state) || !VerifiedAssetBundlePublisher::isActivationState($state)) {
            return false;
        }
        $bundleId = $state['active_bundle'] ?? null;
        if (!is_string($bundleId) || preg_match('/\A[a-z0-9][a-z0-9._-]+\z/D', $bundleId) !== 1) {
            return false;
        }
        $marker = $publicDirectory . '/' . self::BUNDLE_DIRECTORY . '/' . $bundleId . '/.larena-bundle.json';
        if (!is_file($marker) || is_link($marker)) {
            return false;
        }
        $expected = $state['active_bundle_manifest_sha256'] ?? null;

        return is_string($expected) && hash_equals($expected, (string) hash_file('sha256', $marker));
    }

    private static function read(string $path): ?string
    {
        if (!is_file($path) || is_link($path) || (int) @filesize($path) > self::MAX_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }
}
