<?php

declare(strict_types=1);

require_once __DIR__.'/../bootstrap.php';
require_once __DIR__.'/../support/sitepack-fixtures.php';

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Runtime\SitePackOperationHandlers;
use Larena\Core\SitePack\SitePackLimits;
use Larena\Core\SitePack\SitePackPaths;

$root = sitepackTemporaryDirectory('operations');
$outside = sitepackTemporaryDirectory('operations-outside');
$linesBytes = sitepackLines([['id' => 'a', 'n' => 1], ['id' => 'b', 'n' => 2]]);
$base = [['id' => 'larena.test.records', 'path' => 'artifacts/records.jsonl', 'bytes' => $linesBytes, 'lines' => 2]];
sitepackCraft($root.'/site.sitepack', $base);
sitepackCraft($outside.'/other.sitepack', $base);

$handlers = new SitePackOperationHandlers(new SitePackLimits(), $root);
$descriptors = SitePackOperationHandlers::descriptors();
$run = static fn (string $name, array $input): array => $handlers->handle($descriptors[$name], new OperationContext('user:1', 'corr-1', metadata: $input));

// Both operations are declared, read-only and carried by the sitepack handler.
$refs = CoreOperationProvider::handlerRefs();
sitepackAssert(($refs['core.sitepack.validate'] ?? null) === 'core.handler.sitepack', 'validate has a handler ref');
sitepackAssert(($refs['core.sitepack.verify_integrity'] ?? null) === 'core.handler.sitepack', 'verify has a handler ref');
sitepackAssert($descriptors['core.sitepack.validate']->accessScope === 'core.solution.read', 'validate needs read access');

// Verify reads every artifact with its digest.
$verified = $run('core.sitepack.verify_integrity', ['archive' => 'site.sitepack']);
sitepackAssert($verified['intact'] === true && $verified['artifacts'] === 1 && $verified['bytes'] === strlen($linesBytes), 'archive verifies');

// Validate reads the manifest and catalog of that archive.
$zip = new ZipArchive();
$zip->open($root.'/site.sitepack');
$manifest = (string) $zip->getFromName(SitePackPaths::MANIFEST);
$catalog = (string) $zip->getFromName(SitePackPaths::CATALOG);
$zip->close();
$valid = $run('core.sitepack.validate', ['manifest_json' => $manifest, 'catalog_json' => $catalog]);
sitepackAssert($valid['valid'] === true && $valid['artifacts'] === 1 && $valid['package_id'] === $verified['package_id'], 'manifest validates');

// A catalog that does not match the package identity is refused.
$tampered = str_replace('records.jsonl', 'record5.jsonl', $catalog);
sitepackAssertRejected(static fn () => $run('core.sitepack.validate', ['manifest_json' => $manifest, 'catalog_json' => $tampered]), 'sitepack_package_identity_mismatch', 'tampered catalog refused');

// A damaged artifact is refused on read.
copy($root.'/site.sitepack', $root.'/broken.sitepack');
sitepackCraft($root.'/broken.sitepack', $base, mutateZip: static function (ZipArchive $z): void {
    $z->addFromString('artifacts/records.jsonl', "{\"id\":\"x\",\"n\":9}\n{\"id\":\"y\",\"n\":9}\n");
});
$failed = false;
try {
    $run('core.sitepack.verify_integrity', ['archive' => 'broken.sitepack']);
} catch (Throwable) {
    $failed = true;
}
sitepackAssert($failed, 'damaged artifact refused');

// Paths leaving the folder are refused.
foreach (['../'.basename($outside).'/other.sitepack', '/etc/passwd', 'missing.sitepack', 'site.txt'] as $bad) {
    $refused = false;
    try {
        $run('core.sitepack.verify_integrity', ['archive' => $bad]);
    } catch (Throwable) {
        $refused = true;
    }
    sitepackAssert($refused, 'refused: '.$bad);
}

sitepackRemoveTree($root);
sitepackRemoveTree($outside);
echo "SitePackOperationHandlersTest: ok\n";
