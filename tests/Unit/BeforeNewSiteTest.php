<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Runtime\ScopeOperationHandlers;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Site\SiteScopes;

// Whoever keeps memberships and roles is asked before every new site, in the transaction the site is stored in.

$connection = larena_core_scope_plane_connection();
/** @var ArrayObject<int, string> $told */
$told = new ArrayObject();
$fails = new ArrayObject(['now' => false]);
$scopes = new DatabaseScopeRegistry($connection, static function (ScopeRef $site, string $actor) use ($told, $fails, $connection): void {
    assert($connection->transactionLevel() > 0, 'asked in a transaction');
    assert($connection->table('larena_core_scopes')->where('scope_ref', $site->toString())->doesntExist(), 'asked before the site is there');
    $connection->table('larena_core_scope_memberships')->insert(['scope_ref' => $site->toString(), 'subject_ref' => 'service:written', 'status' => 'active', 'created_by' => $actor]);
    if ($fails['now']) {
        throw new RuntimeException('not written');
    }
    $told->append($site->toString() . ' ' . $actor);
});

$scopes->create(ScopeRef::parse('site:one'), 'One', 'core.install');
(new SiteScopes($scopes, $connection))->create('two', 'Two', 'user:admin_identity:1');
(new ScopeOperationHandlers($scopes))->handle(ScopeOperationHandlers::descriptors()['core.scope.create'],
    new OperationContext('user:admin_identity:2', 'correlation', metadata: ['scope_ref' => 'site:three', 'kind' => 'site', 'name' => 'Three']));
$scopes->siteForLegacyRef('scope:four', 'migration:four');
assert($told->getArrayCopy() === ['site:one core.install', 'site:two user:admin_identity:1', 'site:three user:admin_identity:2', 'site:four migration:four']);

// Not a new site: a site found by its older reference, another kind of scope, a site refused.
$scopes->siteForLegacyRef('scope:four', 'migration:four');
$scopes->create(ScopeRef::parse('organization:firm'), 'Firm', 'user:admin_identity:1');
$scopes->create(ScopeRef::parse('space:help'), 'Help', 'user:admin_identity:1', ScopeRef::parse('site:one'));
foreach (['site:one', 'site:five'] as $refused) {
    try {
        $scopes->create(ScopeRef::parse($refused), 'Refused', 'user:admin_identity:1', $refused === 'site:five' ? ScopeRef::parse('organization:nowhere') : null);
        throw new LogicException('a refused site was made');
    } catch (ScopeBoundaryViolation) {
    }
}
assert(count($told) === 4 && $connection->table('larena_core_scope_memberships')->count() === 4);

// What is thrown there leaves no site, and what was written goes with it.
$fails['now'] = true;
try {
    $scopes->create(ScopeRef::parse('site:five'), 'Five', 'user:admin_identity:1');
    throw new LogicException('a site was made without what goes before it');
} catch (RuntimeException $failure) {
    assert($failure->getMessage() === 'not written');
}
assert(!$scopes->exists('site:five') && $connection->table('larena_core_scope_memberships')->where('scope_ref', 'site:five')->doesntExist());
$fails['now'] = false;
assert($scopes->create(ScopeRef::parse('site:five'), 'Five', 'user:admin_identity:1')->ref->toString() === 'site:five');

echo "BeforeNewSiteTest passed.\n";
