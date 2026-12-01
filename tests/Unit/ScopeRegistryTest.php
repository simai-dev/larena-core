<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';

use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;

$connection = larena_core_scope_plane_connection();
$scopes = new DatabaseScopeRegistry($connection);

// A site exists without an organization parent: Larena CMS installs without
// the notion of a company.
$site = ScopeRef::of(ScopeKind::Site, 'main');
$record = $scopes->create($site, 'Main site', 'actor:installer', null, 'corr-1');
assert($record->status === ScopeStatus::Active);
assert($record->parentRef === null);
assert($scopes->read($site)?->name === 'Main site');

// An organization owns two sites.
$organization = ScopeRef::of(ScopeKind::Organization, 'acme');
$scopes->create($organization, 'Acme', 'actor:installer');
$first = ScopeRef::of(ScopeKind::Site, 'acme-ru');
$second = ScopeRef::of(ScopeKind::Site, 'acme-en');
$scopes->create($first, 'Acme RU', 'actor:installer', $organization);
$scopes->create($second, 'Acme EN', 'actor:installer', $organization);
assert($scopes->read($first)?->parentRef?->equals($organization) === true);
assert(count($scopes->list(ScopeKind::Site)) === 3);
assert(count($scopes->list(ScopeKind::Organization)) === 1);

// A space lives inside a site, and only there.
$space = ScopeRef::of(ScopeKind::Space, 'handbook');
$scopes->create($space, 'Handbook', 'actor:installer', $first);
assert($scopes->read($space)?->parentRef?->equals($first) === true);
assert(ScopeRef::parse('space:handbook')->kind === ScopeKind::Space);
foreach ([null, $organization] as $wrongParent) {
    try {
        $scopes->create(ScopeRef::of(ScopeKind::Space, 'loose'), 'Loose', 'actor:installer', $wrongParent);
        $refused = false;
    } catch (ScopeBoundaryViolation) {
        $refused = true;
    }
    assert($refused, 'a space outside a site is refused');
}
assert(!ScopeKind::Site->acceptsParent(ScopeKind::Space));
assert($scopes->read(ScopeRef::of(ScopeKind::Space, 'loose')) === null);

// A space is closed until it is opened: its reading is members, then what it is set to, with its profile.
assert($scopes->read($space)?->reading === SpaceReading::Members);
assert($scopes->read($space)?->profile === null);
$opened = $scopes->setSpaceReading($space, SpaceReading::SignedIn, 'documentation');
assert($opened->reading === SpaceReading::SignedIn && $opened->profile === 'documentation');
assert($scopes->read($space)?->toArray()['reading'] === 'signed_in');
assert(!array_key_exists('reading', $scopes->read($first)?->toArray() ?? []), 'a site carries no reading');
assert($scopes->read($first)?->reading === null);
foreach ([
    static fn () => $scopes->setSpaceReading($first, SpaceReading::Public),
    static fn () => $scopes->setSpaceReading(ScopeRef::of(ScopeKind::Space, 'missing'), SpaceReading::Public),
    static fn () => $scopes->setSpaceReading($space, SpaceReading::Public, 'Not A Profile'),
] as $refusedReading) {
    $readingRefused = false;
    try {
        $refusedReading();
    } catch (ScopeBoundaryViolation | InvalidArgumentException) {
        $readingRefused = true;
    }
    assert($readingRefused, 'reading only for a live space with a valid profile');
}

// Resolution by raw reference never joins across packages.
assert($scopes->resolve('site:acme-ru') !== null);
assert($scopes->resolve('site:missing') === null);
assert($scopes->resolve('not a reference') === null);
assert($scopes->exists('organization:acme'));

// Archive keeps reads and blocks writes bound to the archived scope.
$archived = $scopes->archive($organization, 'actor:admin', 'corr-2');
assert($archived->status === ScopeStatus::Archived);
assert($scopes->read($organization)?->status === ScopeStatus::Archived);
assert(count($scopes->list(ScopeKind::Organization)) === 0);
assert(count($scopes->list(ScopeKind::Organization, true)) === 1);

$explain = $scopes->explain($organization);
assert($explain['exists'] === true);
assert($explain['accepts_write'] === false);

echo "Scope registry contract passed.\n";
