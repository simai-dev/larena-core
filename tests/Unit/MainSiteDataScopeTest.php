<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Starter\ScopeBaselineInstaller;

// The main site has a data scope from the day it is made, and an installation without one gets it when it is updated, by
// the same step. A name the site has already is kept.

/** @return array{0: DatabaseScopeRegistry, 1: ScopeBaselineInstaller} */
$product = static function (?Connection $connection = null, string $root = 'site:main'): array {
    $connection ??= larena_core_scope_plane_connection();
    $scopes = new DatabaseScopeRegistry($connection);

    return [$scopes, new ScopeBaselineInstaller($connection, $scopes, new DatabasePlaneRegistry($connection, $scopes), ScopeRef::parse($root), 'Root')];
};
$migrate = static function (ScopeBaselineInstaller $installer): void {
    $before = Container::getInstance();
    $app = new Container();
    $app->instance(ScopeBaselineInstaller::class, $installer);
    Container::setInstance($app);
    try {
        $migration = require __DIR__ . '/../../database/migrations/platform/2026_12_23_000001_name_data_scope_of_main_site.php';
        assert($migration instanceof Migration && method_exists($migration, 'up'));
        $migration->up();
    } finally {
        Container::setInstance($before);
    }
};
$main = ScopeRef::parse('site:main');
/** @phpstan-impure */
$dataOf = static fn (DatabaseScopeRegistry $of): ?string => $of->read(ScopeRef::parse('site:main'))?->dataRef();

// A new installation.
[$scopes, $installer] = $product();
assert($installer->nameDataScope() === null, 'no site yet, nothing to name');
$applied = $installer->apply();
assert($scopes->read($main)?->dataRef() === 'scope:main' && $scopes->resolve('scope:main')?->ref->toString() === 'site:main');
assert($applied['created'] === ['site:main', 'scope:main', 'site:main/groups', 'site:main/groups#administrators']);
assert($installer->apply()['status'] === 'already_applied' && $installer->nameDataScope() === null);

// An installation made before: the update names it, once.
[$scopes, $installer] = $product();
$scopes->create($main, 'Main site', 'core.install');
$before = $dataOf($scopes);
$migrate($installer);
assert([$before, $dataOf($scopes)] === ['site:main', 'scope:main']);
$migrate($installer);
assert($scopes->read($main)?->legacyRef === 'scope:main');

// The name its data was stored under stays.
[$scopes, $installer] = $product();
$scopes->create($main, 'Main site', 'core.install');
$scopes->assignLegacyRef($main, 'scope:earlier');
$migrate($installer);
$installer->apply();
assert($scopes->read($main)?->dataRef() === 'scope:earlier' && $scopes->resolve('scope:main') === null);

// A name another site holds is not taken from it, and the installation goes on.
[$scopes, $installer] = $product();
$scopes->create(ScopeRef::parse('site:other'), 'Other', 'user:admin_identity:1');
$scopes->assignLegacyRef(ScopeRef::parse('site:other'), 'scope:main');
$installer->apply();
assert($scopes->read($main)?->legacyRef === null && $scopes->resolve('scope:main')?->ref->toString() === 'site:other');

// A product whose root is no site (a server panel) has none.
[$scopes, $installer] = $product(root: 'organization:server');
$installer->apply();
$migrate($installer);
assert($scopes->read(ScopeRef::parse('organization:server'))?->legacyRef === null && count($scopes->list()) === 1);

// Before the column there is nothing to write to.
$connection = larena_core_scope_plane_connection();
$connection->getSchemaBuilder()->table('larena_core_scopes', static function (Illuminate\Database\Schema\Blueprint $table): void {
    $table->dropUnique(['legacy_ref']);
    $table->dropColumn('legacy_ref');
});
[$scopes, $installer] = $product($connection);
assert($installer->apply()['created'][0] === 'site:main' && $installer->nameDataScope() === null);

echo "MainSiteDataScopeTest passed.\n";
