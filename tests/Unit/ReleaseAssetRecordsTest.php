<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Larena\Core\Assets\ReleaseAssetRecords;

$root = sys_get_temp_dir() . '/larena-release-asset-records-' . bin2hex(random_bytes(6));
$release = $root . '/release';
$storage = $root . '/storage/app/larena/core-assets';
$public = $root . '/release/public';
$expect = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'ReleaseAssetRecordsTest failed: ' . $message . PHP_EOL);
        exit(1);
    }
};
$bundle = static function (string $id) use ($public): string {
    $directory = $public . '/larena/assets/sf/' . $id;
    mkdir($directory, 0775, true);
    file_put_contents($directory . '/.larena-bundle.json', json_encode(['schema' => 'larena.core_assets.immutable_bundle', 'schema_version' => 2, 'bundle_id' => $id]));

    return hash_file('sha256', $directory . '/.larena-bundle.json');
};
$carry = static function (string $id, string $manifestSha) use ($release): array {
    $records = $release . '/' . ReleaseAssetRecords::RELEASE_DIRECTORY;
    is_dir($records) || mkdir($records, 0775, true);
    $active = json_encode(['schema' => 'larena.core_assets.activation_state', 'schema_version' => 2, 'active_bundle' => $id, 'active_bundle_manifest_sha256' => $manifestSha]);
    $receipt = json_encode(['schema' => 'larena.core_assets.route_receipt', 'schema_version' => 1, 'bundle_id' => $id]);
    file_put_contents($records . '/sf-active.json', $active);
    file_put_contents($records . '/sf-route-receipt.json', $receipt);

    return [$active, $receipt];
};
$sync = static fn (): string => ReleaseAssetRecords::sync($release . '/' . ReleaseAssetRecords::RELEASE_DIRECTORY, $storage, $public);

try {
    mkdir($release, 0775, true);

    // A release without carried records (an installer-made site) leaves the storage alone.
    $expect($sync() === 'absent' && !is_dir($storage), 'no records must change nothing');

    // A release unpacked without the installer: the records are put in place, the receipt with them.
    [$active, $receipt] = $carry('sf-one', $bundle('sf-one'));
    $expect($sync() === 'placed', 'carried records of a present bundle must be placed');
    $expect(file_get_contents($storage . '/sf-active.json') === $active && file_get_contents($storage . '/sf-route-receipt.json') === $receipt, 'placed bytes must be the carried bytes');
    $expect($sync() === 'current', 'a second boot must find the records current');

    // An update to a release with another bundle: the shared storage follows the new release.
    [$active] = $carry('sf-two', $bundle('sf-two'));
    $expect($sync() === 'placed' && file_get_contents($storage . '/sf-active.json') === $active, 'a new bundle must replace the records');

    // A record naming a bundle this release does not hold, or with another marker hash, is refused; storage stays.
    $before = file_get_contents($storage . '/sf-active.json');
    $carry('sf-missing', str_repeat('a', 64));
    $expect($sync() === 'refused' && file_get_contents($storage . '/sf-active.json') === $before, 'a missing bundle must be refused');
    $carry('sf-two', str_repeat('b', 64));
    $expect($sync() === 'refused' && file_get_contents($storage . '/sf-active.json') === $before, 'a wrong marker hash must be refused');

    // A record that is not an activation state is refused.
    file_put_contents($release . '/' . ReleaseAssetRecords::RELEASE_DIRECTORY . '/sf-active.json', '{"schema":"other"}');
    $expect($sync() === 'refused', 'a foreign record must be refused');
} finally {
    if (is_dir($root)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
}

echo "ReleaseAssetRecordsTest passed.\n";
