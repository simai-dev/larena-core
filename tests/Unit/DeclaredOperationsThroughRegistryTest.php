<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';
require_once __DIR__ . '/../support/operation-registry-fixtures.php';
require_once __DIR__ . '/../support/environment-profile-fixtures.php';

use Larena\Core\Contracts\NodeTrustVerifier;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Enums\CapabilityPresence;
use Larena\Core\Enums\EnvironmentCapability;
use Larena\Core\Enums\PlaneKind;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Exceptions\OperationNotRegistered;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Plane\DatabaseMembershipResolver;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Runtime\CatalogOperationHandler;
use Larena\Core\Runtime\ConnectionOperationTransactionBoundary;
use Larena\Core\Runtime\EnvironmentOperationHandlers;
use Larena\Core\Runtime\LocalTransport;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Runtime\OperationRegistryOperationHandlers;
use Larena\Core\Runtime\PlaneOperationHandlers;
use Larena\Core\Runtime\RegistryOperationRuntime;
use Larena\Core\Runtime\ResolvingTransportResolver;
use Larena\Core\Runtime\ScopeOperationHandlers;
use Larena\Core\Runtime\StaticTopologyBinding;
use Larena\Core\Runtime\SyncOperationRuntime;
use Larena\Core\Runtime\TransportOperationHandlers;
use Larena\Core\Runtime\UndeclaredCapabilityGate;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;

/**
 * Core operations that only a shared test reached before (code-to-TZ slice 2026-12-06), each called by its name
 * through the operation registry: the declaration names the handler, the catalog builds it, the runtime gates and
 * audits it, as Admin, REST, MCP and AI call it.
 */
$connection = larena_core_scope_plane_connection();
$scopes = new DatabaseScopeRegistry($connection);
$planes = new DatabasePlaneRegistry($connection, $scopes);
$memberships = new DatabaseMembershipResolver($connection, $planes);
$registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider()]);

$profile = environment_profile([EnvironmentCapability::Redis->value => CapabilityPresence::Present], 'slice_profile');
$detector = environment_detector_answering(false);
$trusted = new class implements NodeTrustVerifier {
    public function isTrusted(string $nodeId): bool
    {
        return $nodeId === 'node-trusted';
    }
};

/** @return array{0: RegistryOperationRuntime, 1: LarenaTestAuditRecorder} */
$compose = static function (bool $allow) use ($connection, $scopes, $planes, $memberships, $registry, $profile, $detector, $trusted): array {
    $catalog = new OperationHandlerCatalog();
    $handler = new CatalogOperationHandler($registry, $catalog);
    $audit = new LarenaTestAuditRecorder();
    $sync = new SyncOperationRuntime(new LarenaTestAllowGate($allow), new UndeclaredCapabilityGate(), $audit, $handler, new ConnectionOperationTransactionBoundary($connection));
    $runtime = new RegistryOperationRuntime($registry, $sync, $handler);
    $topology = new StaticTopologyBinding('node-a', ['core.scope.list' => 'node-b']);
    $catalog->register('core.handler.scope', static fn (): ScopeOperationHandlers => new ScopeOperationHandlers($scopes));
    $catalog->register('core.handler.plane', static fn (): PlaneOperationHandlers => new PlaneOperationHandlers($planes, $memberships));
    $catalog->register('core.handler.operation_registry', static fn (): OperationRegistryOperationHandlers => new OperationRegistryOperationHandlers($registry));
    $catalog->register('core.handler.environment', static fn (): EnvironmentOperationHandlers => new EnvironmentOperationHandlers($profile, $detector));
    $catalog->register('core.handler.transport', static fn (): TransportOperationHandlers => new TransportOperationHandlers(
        new ResolvingTransportResolver($registry, new LocalTransport($sync), $topology),
        $trusted,
    ));

    return [$runtime, $audit];
};
[$runtime, $audit] = $compose(true);
[$denied] = $compose(false);
$run = static function (RegistryOperationRuntime $runtime, string $name, array $input): OperationResult {
    return $runtime->execute($name, new OperationContext('actor:admin', 'corr-' . bin2hex(random_bytes(4)), metadata: $input));
};
$ok = static function (OperationResult $result, string $what): array {
    assert($result->successful(), $what . ': ' . json_encode($result->runtimeTrace));

    return $result->payload ?? [];
};
$audited = static fn (LarenaTestAuditRecorder $audit, string $operation): bool => array_filter($audit->events, static fn (array $event): bool => $event['operation'] === $operation) !== [];

$scopes->create(ScopeRef::of(ScopeKind::Site, 'main'), 'Main site', 'actor:installer');
$scopes->create(ScopeRef::of(ScopeKind::Site, 'old'), 'Old site', 'actor:installer');

// core.environment.detect: what the host shows, against the declared profile, without changing it.
$detected = $ok($run($runtime, 'core.environment.detect', []), 'detect');
assert($detected['declared_profile'] === 'slice_profile' && $detected['declaration_changed'] === false);
assert($detected['detected'][EnvironmentCapability::Redis->value] === 'absent' && $detected['mismatch_count'] >= 1);

// core.environment.explain: the profile, its fingerprint and the rule for the unknown; no secret in it.
$explained = $ok($run($runtime, 'core.environment.explain', []), 'environment explain');
assert($explained['profile_id'] === 'slice_profile' && is_string($explained['fingerprint']) && $explained['unknown_is_absent'] === true);
assert(preg_match('/password|secret|token|api_key/i', (string) json_encode($explained)) === 0, 'the explanation names no secret');

// core.operation_registry.describe: a known operation with its schema and risk; an unknown one is refused.
$described = $ok($run($runtime, 'core.operation_registry.describe', ['operation' => 'core.scope.archive']), 'describe');
assert($described['operation']['risk'] === 'change' && $described['operation']['access_scope'] === 'core.scope.manage');
assert(is_array($described['operation']['input']) && $described['operation']['input'] !== []);
$unknown = $run($runtime, 'core.operation_registry.describe', ['operation' => 'core.nothing.here']);
assert(!$unknown->successful() && $unknown->decision->reasonCode === 'handler_failed');
$notRegistered = false;
try {
    $registry->describe('core.nothing.here');
} catch (OperationNotRegistered) {
    $notRegistered = true;
}
assert($notRegistered, 'the registry names an unknown operation OperationNotRegistered');

// core.scope.list: archived scopes stay hidden unless asked for.
$ok($run($runtime, 'core.scope.archive', ['scope_ref' => 'site:old']), 'archive old');
$listed = array_column($ok($run($runtime, 'core.scope.list', ['kind' => 'site']), 'list')['scopes'], 'scope_ref');
assert($listed === ['site:main'], json_encode($listed));
$all = array_column($ok($run($runtime, 'core.scope.list', ['kind' => 'site', 'include_archived' => true]), 'list all')['scopes'], 'scope_ref');
sort($all);
assert($all === ['site:main', 'site:old']);

// core.scope.archive: the status changes, a repeat changes nothing more, the change is audited, no right means no change.
$audit->events = [];
$archived = $ok($run($runtime, 'core.scope.archive', ['scope_ref' => 'site:main']), 'archive');
assert($archived['scope']['status'] === 'archived' && $audited($audit, 'core.scope.archive'));
assert($ok($run($runtime, 'core.scope.archive', ['scope_ref' => 'site:main']), 'archive again')['scope']['status'] === 'archived');
$scopes->create(ScopeRef::of(ScopeKind::Site, 'kept'), 'Kept', 'actor:installer');
$refused = $run($denied, 'core.scope.archive', ['scope_ref' => 'site:kept']);
assert(!$refused->successful() && $refused->decision->reasonCode === 'test_access_denied');
assert($scopes->read(ScopeRef::of(ScopeKind::Site, 'kept'))?->status->value === 'active', 'a refused archive changes nothing');

// core.scope.restore: the archived scope is active again, a repeat changes nothing more, the change is audited, no right
// means no change, an unknown scope is refused. A space is restored by the same operation.
$audit->events = [];
$restored = $ok($run($runtime, 'core.scope.restore', ['scope_ref' => 'site:main']), 'restore');
assert($restored['scope']['status'] === 'active' && $restored['changed'] === true && $audited($audit, 'core.scope.restore'));
// A repeat: the scope stays active, its row is not touched, and the result says nothing was changed.
$rowBefore = (array) $connection->table('larena_core_scopes')->where('scope_ref', 'site:main')->first();
$again = $ok($run($runtime, 'core.scope.restore', ['scope_ref' => 'site:main']), 'restore again');
assert($again['scope']['status'] === 'active' && $again['changed'] === false);
assert((array) $connection->table('larena_core_scopes')->where('scope_ref', 'site:main')->first() === $rowBefore, 'a repeated restore wrote the scope');
$refusedRestore = $run($denied, 'core.scope.restore', ['scope_ref' => 'site:old']);
assert(!$refusedRestore->successful() && $refusedRestore->decision->reasonCode === 'test_access_denied');
assert($scopes->read(ScopeRef::of(ScopeKind::Site, 'old'))?->status->value === 'archived', 'a refused restore changes nothing');
$missingRestore = $run($runtime, 'core.scope.restore', ['scope_ref' => 'site:nowhere']);
assert(!$missingRestore->successful() && $missingRestore->decision->reasonCode === 'handler_failed');
// A space is archived by core.scope.archive as a site is (Specs core.scope_model): the declared input takes space:,
// the status changes, the change is audited, a repeat changes nothing more, no right means no change.
$scopes->create(ScopeRef::of(ScopeKind::Space, 'handbook'), 'Handbook', 'actor:installer', ScopeRef::of(ScopeKind::Site, 'main'));
foreach (['core.scope.archive', 'core.scope.restore'] as $operation) {
    $pattern = $registry->describe($operation)->toArray()['input']['properties']['scope_ref']['pattern'];
    foreach (['site:main', 'organization:acme', 'space:handbook'] as $accepted) {
        assert(preg_match('/' . $pattern . '/', $accepted) === 1, $operation . ' must take ' . $accepted);
    }
    assert(preg_match('/' . $pattern . '/', 'plane:groups') === 0 && preg_match('/' . $pattern . '/', 'space:') === 0);
}
$refusedSpace = $run($denied, 'core.scope.archive', ['scope_ref' => 'space:handbook']);
assert(!$refusedSpace->successful() && $refusedSpace->decision->reasonCode === 'test_access_denied');
assert($scopes->read(ScopeRef::of(ScopeKind::Space, 'handbook'))?->status->value === 'active', 'a refused archive of a space changes nothing');
$auditedTimes = static fn (LarenaTestAuditRecorder $audit, string $operation): int => count(array_filter($audit->events, static fn (array $event): bool => $event['operation'] === $operation));
$archivesAudited = $auditedTimes($audit, 'core.scope.archive');
$spaceArchived = $ok($run($runtime, 'core.scope.archive', ['scope_ref' => 'space:handbook']), 'archive a space');
assert($spaceArchived['scope']['status'] === 'archived' && $spaceArchived['scope']['kind'] === 'space' && $spaceArchived['scope']['parent_scope_ref'] === 'site:main');
assert($auditedTimes($audit, 'core.scope.archive') > $archivesAudited, 'archiving a space is audited');
assert($ok($run($runtime, 'core.scope.archive', ['scope_ref' => 'space:handbook']), 'archive a space again')['scope']['status'] === 'archived');
assert($scopes->read(ScopeRef::of(ScopeKind::Site, 'main'))?->status->value === 'active', 'archiving a space leaves its site');
$refusedSpaceRestore = $run($denied, 'core.scope.restore', ['scope_ref' => 'space:handbook']);
assert(!$refusedSpaceRestore->successful() && $scopes->read(ScopeRef::of(ScopeKind::Space, 'handbook'))?->status->value === 'archived');
$restoresAudited = $auditedTimes($audit, 'core.scope.restore');
$spaceRestored = $ok($run($runtime, 'core.scope.restore', ['scope_ref' => 'space:handbook']), 'restore a space');
assert($spaceRestored['scope']['status'] === 'active' && $spaceRestored['scope']['kind'] === 'space' && $spaceRestored['scope']['parent_scope_ref'] === 'site:main');
assert($auditedTimes($audit, 'core.scope.restore') > $restoresAudited, 'restoring a space is audited');
$describedRestore = $ok($run($runtime, 'core.operation_registry.describe', ['operation' => 'core.scope.restore']), 'describe restore');
assert($describedRestore['operation']['risk'] === $described['operation']['risk'] && $describedRestore['operation']['access_scope'] === $described['operation']['access_scope']);

// core.scope.explain: kind, parent and status.
$scopes->create(ScopeRef::of(ScopeKind::Organization, 'acme'), 'Acme', 'actor:installer');
$scopes->create(ScopeRef::of(ScopeKind::Site, 'shop'), 'Shop', 'actor:installer', ScopeRef::of(ScopeKind::Organization, 'acme'));
$scopeExplained = $ok($run($runtime, 'core.scope.explain', ['scope_ref' => 'site:shop']), 'scope explain');
assert($scopeExplained['exists'] === true && $scopeExplained['kind'] === 'site' && $scopeExplained['status'] === 'active');
assert($scopeExplained['parent_scope_ref'] === 'organization:acme', json_encode($scopeExplained));

// core.scope.resolve_ref: a known reference resolves, an unknown one does not, a malformed one is refused.
assert($ok($run($runtime, 'core.scope.resolve_ref', ['scope_ref' => 'site:shop']), 'resolve')['resolved'] === true);
assert($ok($run($runtime, 'core.scope.resolve_ref', ['scope_ref' => 'site:absent']), 'resolve absent')['resolved'] === false);
$malformed = $run($runtime, 'core.scope.resolve_ref', ['scope_ref' => 'not a reference']);
assert(!$malformed->successful() || $malformed->payload['resolved'] === false);

// A plane with a tree: company > sales > north.
$plane = $planes->createPlane(ScopeRef::of(ScopeKind::Site, 'shop'), 'staff', PlaneKind::Tree, 'Staff', 'actor:admin');
$company = $planes->createNode($plane->planeId, 'company', 'Company', 'actor:admin');
$sales = $planes->createNode($plane->planeId, 'sales', 'Sales', 'actor:admin', $company->nodeId);
$north = $planes->createNode($plane->planeId, 'north', 'North', 'actor:admin', $sales->nodeId);

// core.plane.resolve_ancestry: the chain from the root down to the node, in order.
$ancestry = array_column($ok($run($runtime, 'core.plane.resolve_ancestry', ['node_id' => $north->nodeId]), 'ancestry')['ancestry'], 'node_id');
assert($ancestry === [$company->nodeId, $sales->nodeId, $north->nodeId], json_encode($ancestry));

// core.plane.membership.revoke: the member leaves resolve_members; the change is audited.
$memberships->assign($sales->nodeId, 'user:7', 'actor:admin');
assert(in_array('user:7', $ok($run($runtime, 'core.plane.resolve_members', ['node_id' => $sales->nodeId]), 'members')['subject_refs'], true));
$audit->events = [];
$revoked = $ok($run($runtime, 'core.plane.membership.revoke', ['node_id' => $sales->nodeId, 'subject_ref' => 'user:7']), 'revoke');
assert($revoked['membership']['status'] === 'revoked' && $audited($audit, 'core.plane.membership.revoke'));
assert(!in_array('user:7', $ok($run($runtime, 'core.plane.resolve_members', ['node_id' => $sales->nodeId]), 'members after')['subject_refs'], true));

// core.plane.node.archive: the node is archived and audited; its descendants and the ancestry keep their records (see the report).
$audit->events = [];
$nodeArchived = $ok($run($runtime, 'core.plane.node.archive', ['node_id' => $sales->nodeId]), 'node archive');
assert($nodeArchived['node']['status'] === 'archived' && $audited($audit, 'core.plane.node.archive'));
assert($planes->readNode($north->nodeId)?->status->value === 'active', 'a node archive does not archive descendants');
assert(count($ok($run($runtime, 'core.plane.resolve_ancestry', ['node_id' => $north->nodeId]), 'ancestry after')['ancestry']) === 3, 'the ancestry keeps an archived ancestor');

$memberships->assign($north->nodeId, 'user:8', 'actor:admin');
// core.plane.archive: the status changes, a repeat keeps it, the change is audited.
$audit->events = [];
assert($ok($run($runtime, 'core.plane.archive', ['plane_id' => $plane->planeId]), 'plane archive')['plane']['status'] === 'archived');
assert($ok($run($runtime, 'core.plane.archive', ['plane_id' => $plane->planeId]), 'plane archive again')['plane']['status'] === 'archived');
assert($audited($audit, 'core.plane.archive'));

// core.plane.restore: the archived plane is active again and audited with the reason given; only the plane changes, so a
// node archived on its own stays in the archive and memberships are as they were. The declaration is the archive's.
$ofArchive = $registry->describe('core.plane.archive')->toArray();
$ofRestore = $registry->describe('core.plane.restore')->toArray();
foreach (['risk', 'reversible', 'access_scope', 'transactional', 'transports', 'input'] as $same) {
    assert($ofRestore[$same] === $ofArchive[$same], $same.' of the restore is the one of the archive');
}
$statusOf = static fn (): string => (string) $planes->readPlane($plane->planeId)?->status->value;
$rows = static fn (): array => [
    array_map(static fn (object $row): array => (array) $row, $connection->table('larena_core_plane_nodes')->orderBy('node_id')->get()->all()),
    array_map(static fn (object $row): array => (array) $row, $connection->table('larena_core_memberships')->orderBy('membership_id')->get()->all()),
];
$rowsBefore = $rows();
$refusedPlane = $run($denied, 'core.plane.restore', ['plane_id' => $plane->planeId]);
assert(!$refusedPlane->successful() && $refusedPlane->decision->reasonCode === 'test_access_denied' && $statusOf() === 'archived', 'no right, no restore');
$proposal = $runtime->propose('core.plane.restore', new OperationContext('actor:admin', 'corr-propose', metadata: ['plane_id' => $plane->planeId]));
assert($proposal->successful() && $proposal->payload['receipt']['intended_change'] === ['kind' => 'restore_plane', 'plane_id' => $plane->planeId] && $statusOf() === 'archived');
$audit->events = [];
$planeRestored = $ok($run($runtime, 'core.plane.restore', ['plane_id' => $plane->planeId]), 'plane restore');
assert($planeRestored['plane']['status'] === 'active' && $statusOf() === 'active' && $audited($audit, 'core.plane.restore'));
assert($rows() === $rowsBefore, 'the nodes and memberships are as the archive left them');
assert($planes->readNode($sales->nodeId)?->status->value === 'archived', 'a node archived on its own stays in the archive');
// A repeat, a plane that is not there and a plane of an archived scope are refused, never a silent success.
foreach ([$plane->planeId => 'plane_not_archived', 'site:shop/nowhere' => 'unknown_plane'] as $id => $code) {
    $repeat = $run($runtime, 'core.plane.restore', ['plane_id' => $id]);
    assert(!$repeat->successful() && $repeat->decision->reasonCode === 'handler_failed', $id);
    $said = '';
    try {
        $planes->restorePlane($id, 'actor:admin');
    } catch (ScopeBoundaryViolation $violation) {
        $said = $violation->reasonCode;
    }
    assert($said === $code, $id.': '.$said);
}
$ok($run($runtime, 'core.plane.archive', ['plane_id' => $plane->planeId]), 'plane archive for its scope');
$ok($run($runtime, 'core.scope.archive', ['scope_ref' => 'site:shop']), 'scope archive');
assert(!$run($runtime, 'core.plane.restore', ['plane_id' => $plane->planeId])->successful() && $statusOf() === 'archived', 'an archived site takes no writes');
$ok($run($runtime, 'core.scope.restore', ['scope_ref' => 'site:shop']), 'scope restore');
assert($statusOf() === 'archived', 'a scope brought back does not bring back a plane archived on its own');
// The key stays the archived plane's: another plane cannot take it.
$taken = '';
try {
    $planes->createPlane(ScopeRef::of(ScopeKind::Site, 'shop'), 'staff', PlaneKind::Tree, 'Other', 'actor:admin');
} catch (ScopeBoundaryViolation $violation) {
    $taken = $violation->reasonCode;
}
assert($taken === 'duplicate_identity', $taken);

// core.transport.explain: the chosen transport and why; an operation bound to another node is refused with its reason.
$local = $ok($run($runtime, 'core.transport.explain', ['operation' => 'core.scope.read']), 'transport explain');
assert($local['resolved_kind'] === 'local' && $local['reason_code'] === 'local_transport_resolved');
$remote = $ok($run($runtime, 'core.transport.explain', ['operation' => 'core.scope.list']), 'transport explain remote');
assert($remote['resolved_kind'] === null && $remote['reason_code'] === 'transport_not_allowed' && $remote['target_node_id'] === 'node-b');

// core.transport.verify_node_trust: an unknown node is not trusted, a trusted one is.
assert($ok($run($runtime, 'core.transport.verify_node_trust', ['node_id' => 'node-unknown']), 'trust unknown')['trusted'] === false);
assert($ok($run($runtime, 'core.transport.verify_node_trust', ['node_id' => 'node-trusted']), 'trust known')['trusted'] === true);
$noVerifier = (new TransportOperationHandlers(new ResolvingTransportResolver($registry, new LocalTransport(larena_test_runtime(new LarenaTestProposalHandler())), new StaticTopologyBinding('node-a'))))
    ->handle($registry->descriptorFor('core.transport.verify_node_trust'), new OperationContext('actor:admin', 'corr-trust', metadata: ['node_id' => 'node-trusted']));
assert($noVerifier['trusted'] === false, 'no verifier means no trust');

echo "DeclaredOperationsThroughRegistryTest: ok\n";
