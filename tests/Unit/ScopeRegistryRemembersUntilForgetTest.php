<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';

use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\DatabaseScopeMembershipRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;

// A scope read once is not read again in the same request or job, however long it takes: a slow request crossing a
// second used to read the same scope twice (1.7.74 gates: one more query on a page with a big menu). A worker
// forgets before each job and task (ScopeModelRegistrar); forget() is that boundary here.
$connection = larena_core_scope_plane_connection();
$scopes = new DatabaseScopeRegistry($connection);
$members = new DatabaseScopeMembershipRegistry($connection, $scopes);
$site = ScopeRef::of(ScopeKind::Site, 'main');
$scopes->create($site, 'Main site', 'actor:installer');
$members->assign($site, 'auth:user:1', 'actor:installer');

$queries = 0;
$connection->setEventDispatcher(new \Illuminate\Events\Dispatcher());
$connection->listen(static function () use (&$queries): void {
    $queries++;
});

assert($scopes->read($site)?->status === ScopeStatus::Active);
assert($members->isMember($site, 'auth:user:1'));
$first = $queries;
assert($first > 0, 'the queries are counted');
usleep(1_100_000);
assert($scopes->read($site)?->status === ScopeStatus::Active);
assert($members->isMember($site, 'auth:user:1'));
assert($queries === $first, 'a second later the same scope and membership were read again: '.($queries - $first).' queries');

// Changed behind the registry's back (another process): seen after the boundary, not before.
$connection->table('larena_core_scopes')->where('scope_ref', $site->toString())->update(['status' => ScopeStatus::Archived->value]);
assert($scopes->read($site)?->status === ScopeStatus::Active);
$scopes->forget();
$members->forget();
assert($scopes->read($site)?->status === ScopeStatus::Archived);

echo "Scope registry remembers until forget OK\n";
