<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';
require_once __DIR__ . '/../support/operation-registry-fixtures.php';

use Larena\Core\Contracts\OperationApproval;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Runtime\CatalogOperationHandler;
use Larena\Core\Runtime\ConnectionOperationTransactionBoundary;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Runtime\RegistryOperationRuntime;
use Larena\Core\Runtime\ScopeMembershipOperationHandlers;
use Larena\Core\Runtime\SpaceOperationHandlers;
use Larena\Core\Runtime\SyncOperationRuntime;
use Larena\Core\Runtime\UndeclaredCapabilityGate;
use Larena\Core\Scope\DatabaseScopeMembershipRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\DatabaseScopeResourceBindings;
use Larena\Core\Scope\ScopeAuditEventCatalog;
use Larena\Core\Scope\ScopeRef;

/**
 * The scope model's methods as operations (code-to-TZ slice 2026-12-06): memberships, the default scope, resource
 * bindings, older references and spaces, each called through the operation registry.
 */
$connection = larena_core_scope_plane_connection();
$scopes = new DatabaseScopeRegistry($connection);
$memberships = new DatabaseScopeMembershipRegistry($connection, $scopes);
$resources = new DatabaseScopeResourceBindings($connection, $scopes);
$registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider()]);

/** @return array{0: RegistryOperationRuntime, 1: LarenaTestAuditRecorder} */
$compose = static function (bool $allow) use ($connection, $scopes, $memberships, $resources, $registry): array {
    $catalog = new OperationHandlerCatalog();
    $catalog->register('core.handler.space', static fn (): SpaceOperationHandlers => new SpaceOperationHandlers($scopes));
    $catalog->register('core.handler.scope_membership', static fn (): ScopeMembershipOperationHandlers => new ScopeMembershipOperationHandlers($memberships, $resources, $scopes));
    $handler = new CatalogOperationHandler($registry, $catalog);
    $audit = new LarenaTestAuditRecorder();

    return [new RegistryOperationRuntime($registry, new SyncOperationRuntime(new LarenaTestAllowGate($allow), new UndeclaredCapabilityGate(), $audit, $handler, new ConnectionOperationTransactionBoundary($connection)), $handler), $audit];
};
[$runtime, $audit] = $compose(true);
[$denied] = $compose(false);
$context = static fn (array $input): OperationContext => new OperationContext('actor:admin', 'corr-' . bin2hex(random_bytes(4)), metadata: $input);
$run = static fn (RegistryOperationRuntime $runtime, string $name, array $input): OperationResult => $runtime->execute($name, $context($input));
$ok = static function (OperationResult $result, string $what): array {
    assert($result->successful(), $what . ': ' . json_encode($result->runtimeTrace));

    return $result->payload ?? [];
};

// Every new operation is declared, bound to its handler and gated like its neighbours.
$refs = CoreOperationProvider::handlerRefs();
foreach (array_keys(ScopeMembershipOperationHandlers::descriptors()) as $name) {
    assert($registry->has($name) && $refs[$name] === 'core.handler.scope_membership', $name);
}
foreach (['core.scope.space.list', 'core.scope.space.update'] as $name) {
    assert($registry->has($name) && $refs[$name] === 'core.handler.space', $name);
}
foreach ([...ScopeMembershipOperationHandlers::descriptors(), ...SpaceOperationHandlers::descriptors()] as $descriptor) {
    assert($descriptor->accessScope === ($descriptor->isReadOnly() ? 'core.scope.read' : 'core.scope.manage'), $descriptor->name);
    assert($descriptor->auditEvent === null || in_array($descriptor->auditEvent, ScopeAuditEventCatalog::all(), true), $descriptor->name);
}

$main = ScopeRef::of(ScopeKind::Site, 'main');
$shop = ScopeRef::of(ScopeKind::Site, 'shop');
$scopes->create($main, 'Main site', 'actor:installer');
$scopes->create($shop, 'Shop', 'actor:installer');
$person = 'user:admin_identity:7';

// Assign: the first scope becomes the default; the change is audited.
$assigned = $ok($run($runtime, 'core.scope.membership.assign', ['scope_ref' => 'site:shop', 'subject_ref' => $person]), 'assign');
assert($assigned['member'] === true && $assigned['default_scope']['scope_ref'] === 'site:shop');
assert(array_filter($audit->events, static fn (array $event): bool => $event['operation'] === 'core.scope.membership.assign') !== []);
$ok($run($runtime, 'core.scope.membership.assign', ['scope_ref' => 'site:main', 'subject_ref' => $person]), 'assign main');

// List, a page at a time, with the total.
$listed = $ok($run($runtime, 'core.scope.membership.list', ['subject_ref' => $person, 'limit' => 1]), 'list');
assert(count($listed['scopes']) === 1 && $listed['next_cursor'] === '1' && $listed['total'] === 2);

// The default: read, set among the subject's own scopes, refused outside them.
assert($ok($run($runtime, 'core.scope.default.read', ['subject_ref' => $person]), 'default')['scope']['scope_ref'] === 'site:shop');
assert($ok($run($runtime, 'core.scope.default.set', ['subject_ref' => $person, 'scope_ref' => 'site:main']), 'set default')['scope']['scope_ref'] === 'site:main');
$scopes->create(ScopeRef::of(ScopeKind::Site, 'blog'), 'Blog', 'actor:installer');
assert(!$run($runtime, 'core.scope.default.set', ['subject_ref' => $person, 'scope_ref' => 'site:blog'])->successful());
assert($memberships->defaultScopeOf($person)?->ref->equals($main) === true, 'a refused default changes nothing');

// Revoke: the default falls to the next scope. Without the right nothing changes.
assert(!$run($denied, 'core.scope.membership.revoke', ['scope_ref' => 'site:main', 'subject_ref' => $person])->successful());
assert($memberships->isMember($main, $person));
$revoked = $ok($run($runtime, 'core.scope.membership.revoke', ['scope_ref' => 'site:main', 'subject_ref' => $person]), 'revoke');
assert($revoked['member'] === false && $revoked['default_scope']['scope_ref'] === 'site:shop');

// A malformed subject is refused, not stored.
assert(!$run($runtime, 'core.scope.membership.assign', ['scope_ref' => 'site:main', 'subject_ref' => "bad\nsubject"])->successful());

// Bind runs only against an approved proposal: there is no unbinding.
$bindInput = ['scope_ref' => 'site:shop', 'resource_type' => 'filesystem.logical_file', 'resource_ref' => 'file-1'];
assert($run($runtime, 'core.scope.resource.bind', $bindInput)->decision->reasonCode === 'approval_required');
$proposal = $runtime->propose('core.scope.resource.bind', $context($bindInput));
assert($proposal->successful() && $proposal->payload['receipt']['intended_change']['kind'] === 'bind_scope_resource');
assert($resources->scopeOf('filesystem.logical_file', 'file-1') === null, 'a proposal binds nothing');
$bound = $runtime->execute('core.scope.resource.bind', $context($bindInput), new OperationApproval('core.scope.resource.bind', $proposal->payload['receipt']['proposal_digest'], 'actor:admin'));
assert($bound->successful() && $bound->payload['scope']['scope_ref'] === 'site:shop', json_encode($bound->runtimeTrace));

// Locate: where a resource is, whether it belongs to a scope, the resources of a scope.
$located = $ok($run($runtime, 'core.scope.resource.locate', ['resource_type' => 'filesystem.logical_file', 'resource_ref' => 'file-1', 'scope_ref' => 'site:main']), 'locate');
assert($located['scope']['scope_ref'] === 'site:shop' && $located['belongs'] === false);
$page = $ok($run($runtime, 'core.scope.resource.locate', ['resource_type' => 'filesystem.logical_file', 'scope_ref' => 'site:shop']), 'locate list');
assert($page['resource_refs'] === ['file-1'] && $page['next_cursor'] === null);
assert(!$run($runtime, 'core.scope.resource.locate', ['resource_type' => 'filesystem.logical_file'])->successful());

// An older reference resolves to its scope; an unknown one does not.
$scopes->assignLegacyRef($shop, 'scope:shop');
$legacy = $ok($run($runtime, 'core.scope.legacy_alias.resolve', ['legacy_ref' => 'scope:shop']), 'legacy');
assert($legacy['resolved'] === true && $legacy['scope']['scope_ref'] === 'site:shop');
assert($ok($run($runtime, 'core.scope.legacy_alias.resolve', ['legacy_ref' => 'scope:none']), 'legacy none')['resolved'] === false);

// Spaces: listed by kind; their reading set, the profile kept unless given; refused for a scope that is not a space.
$space = ScopeRef::of(ScopeKind::Space, 'record-' . str_repeat('a', 32));
$scopes->create($space, 'Docs', 'actor:admin', $main);
$scopes->setSpaceReading($space, SpaceReading::Members, 'docara');
$spaces = $ok($run($runtime, 'core.scope.space.list', []), 'spaces')['spaces'];
assert(array_column($spaces, 'scope_ref') === [$space->toString()] && $spaces[0]['reading'] === 'members');
$updated = $ok($run($runtime, 'core.scope.space.update', ['scope_ref' => $space->toString(), 'reading' => 'public']), 'space update');
assert($updated['scope']['reading'] === 'public' && $updated['scope']['profile'] === 'docara');
assert($ok($run($runtime, 'core.scope.space.update', ['scope_ref' => $space->toString(), 'reading' => 'signed_in', 'profile' => 'site']), 'space profile')['scope']['profile'] === 'site');
assert(!$run($runtime, 'core.scope.space.update', ['scope_ref' => 'site:main', 'reading' => 'public'])->successful());
assert(!$run($runtime, 'core.scope.space.update', ['scope_ref' => $space->toString(), 'reading' => 'everyone'])->successful());
assert(!$run($denied, 'core.scope.space.update', ['scope_ref' => $space->toString(), 'reading' => 'members'])->successful());
assert($scopes->read($space)?->reading === SpaceReading::SignedIn, 'a refused update changes nothing');
$scopes->archive($space, 'actor:admin');
assert($ok($run($runtime, 'core.scope.space.list', []), 'spaces archived')['spaces'] === []);
assert(count($ok($run($runtime, 'core.scope.space.list', ['include_archived' => true]), 'spaces all')['spaces']) === 1);

echo "ScopeMembershipOperationHandlersTest: ok\n";
