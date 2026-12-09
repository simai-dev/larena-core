<?php

declare(strict_types=1);

namespace Larena\Core\Contracts;

use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Scope\ScopeRef;

/**
 * Core owns scopes as fixed-shape system records. A site may exist without an
 * organization; an organization never has a parent.
 */
interface ScopeRegistry
{
    public function create(
        ScopeRef $ref,
        string $name,
        string $createdBy,
        ?ScopeRef $parentRef = null,
        ?string $correlationId = null,
    ): ScopeRecord;

    public function read(ScopeRef $ref): ?ScopeRecord;

    /**
     * @return list<ScopeRecord>
     */
    public function list(?ScopeKind $kind = null, bool $includeArchived = false): array;

    public function archive(ScopeRef $ref, string $actorId, ?string $correlationId = null): ScopeRecord;

    /**
     * An archived scope is active again; nothing else about it changes (name, parent, a space's reading and profile,
     * its planes and memberships stay as archiving left them). Restoring an active scope changes nothing; an unknown
     * scope is refused. A scope restored under an archived parent is active itself and stays behind its parent.
     */
    public function restore(ScopeRef $ref, string $actorId, ?string $correlationId = null): ScopeRecord;

    /**
     * @return array<string, mixed>
     */
    public function explain(ScopeRef $ref): array;

    /** Who reads a space's published pages, and the solution that presents it; refused for anything but a live space. */
    public function setSpaceReading(ScopeRef $ref, SpaceReading $reading, ?string $profile = null): ScopeRecord;
}
