<?php

declare(strict_types=1);

namespace Larena\Core\Starter;

use Illuminate\Database\Connection;
use Larena\Core\Contracts\PlaneNodeRecord;
use Larena\Core\Contracts\PlaneRecord;
use Larena\Core\Enums\PlaneKind;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Plane\DatabasePlaneRegistry;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;

/**
 * Creates the product's root scope with its Groups plane and Administrators node.
 *
 * The product declares the root scope (larena-core.first_run.root_scope, owner
 * decision 2026-10-29); the default is the Larena CMS site:main. This is an
 * idempotent install step, not a first-run contributor: FirstRunCoordinator
 * accepts exactly the steps the product declares, so the baseline is created on
 * the install/starter path instead.
 */
final class ScopeBaselineInstaller
{
    public const DEFAULT_SITE_IDENTIFIER = 'main';
    public const GROUPS_PLANE_KEY = 'groups';
    public const ADMINISTRATORS_NODE_KEY = 'administrators';
    public const INSTALLER_ACTOR = 'core.install';

    public const DEFAULT_ROOT_SCOPE_LABEL = 'Main site';

    private readonly ScopeRef $rootScope;

    public function __construct(
        private readonly Connection $connection,
        private readonly DatabaseScopeRegistry $scopes,
        private readonly DatabasePlaneRegistry $planes,
        ?ScopeRef $rootScope = null,
        private readonly string $rootScopeLabel = self::DEFAULT_ROOT_SCOPE_LABEL,
    ) {
        $this->rootScope = $rootScope ?? ScopeRef::of(ScopeKind::Site, self::DEFAULT_SITE_IDENTIFIER);
    }

    /** @phpstan-impure */
    public function isApplied(): bool
    {
        if (!$this->schemaReady()) {
            return false;
        }

        return $this->planes->readNode($this->administratorsNodeId()) !== null;
    }

    /**
     * Idempotent: a second run on a populated installation changes nothing.
     *
     * @return array<string, mixed>
          * @phpstan-impure
     */
    public function apply(?string $correlationId = null): array
    {
        if (!$this->schemaReady()) {
            return ['status' => 'schema_missing', 'created' => []];
        }

        $created = [];
        $siteRef = $this->defaultSiteRef();

        if ($this->scopes->read($siteRef) === null) {
            $this->scopes->create($siteRef, $this->rootScopeLabel, self::INSTALLER_ACTOR, null, $correlationId);
            $created[] = $siteRef->toString();
        }
        $dataScope = $this->nameDataScope();
        if ($dataScope !== null) {
            $created[] = $dataScope;
        }

        $planeId = $this->groupsPlaneId();
        if ($this->planes->readPlane($planeId) === null) {
            $this->planes->createPlane(
                $siteRef,
                self::GROUPS_PLANE_KEY,
                PlaneKind::Flat,
                'Groups',
                self::INSTALLER_ACTOR,
                $correlationId,
            );
            $created[] = $planeId;
        }

        $nodeId = $this->administratorsNodeId();
        if ($this->planes->readNode($nodeId) === null) {
            $this->planes->createNode(
                $planeId,
                self::ADMINISTRATORS_NODE_KEY,
                'Administrators',
                self::INSTALLER_ACTOR,
                null,
                0,
                $correlationId,
            );
            $created[] = $nodeId;
        }

        return [
            'status' => $created === [] ? 'already_applied' : 'applied',
            'created' => $created,
            'site_scope_ref' => $siteRef->toString(),
            'groups_plane_id' => $planeId,
            'administrators_node_id' => $nodeId,
        ];
    }

    /**
     * The data scope of the product's main site, `scope:<identifier>`, written where there is none: a site's storages live
     * in it (ScopeRecord::dataRef()), as every other site's do from the day it is made. The one step for a new
     * installation and for the update of one without it. A name the site has already is kept, whatever it is — its data was
     * stored under it (owner's choice 2026-10-31) — and nothing is written for a root that is no site, or for a name taken.
     *
     * The migration 2026_12_23_000001_name_data_scope_of_main_site calls this method, and a migration runs on an older
     * installation whenever it is updated, years later too: do not remove it, rename it or change what it does, or that
     * installation will not update.
     *
     * @phpstan-impure
     *
     * @return string|null the name written now
     */
    public function nameDataScope(): ?string
    {
        $builder = $this->connection->getSchemaBuilder();
        if ($this->rootScope->kind !== ScopeKind::Site || !$builder->hasTable(DatabaseScopeRegistry::TABLE)
            || !$builder->hasColumn(DatabaseScopeRegistry::TABLE, 'legacy_ref')) {
            return null;
        }
        $site = $this->scopes->read($this->rootScope);
        $name = 'scope:' . $this->rootScope->identifier;
        if ($site === null || $site->legacyRef !== null || $this->scopes->resolveLegacy($name) !== null) {
            return null;
        }
        $this->scopes->assignLegacyRef($this->rootScope, $name);

        return $name;
    }

    /** The product's root scope (site:main for the Larena CMS). */
    public function defaultSiteRef(): ScopeRef
    {
        return $this->rootScope;
    }

    public function groupsPlaneId(): string
    {
        return PlaneRecord::identity($this->defaultSiteRef(), self::GROUPS_PLANE_KEY);
    }

    public function administratorsNodeId(): string
    {
        return PlaneNodeRecord::identity($this->groupsPlaneId(), self::ADMINISTRATORS_NODE_KEY);
    }

    private function schemaReady(): bool
    {
        $builder = $this->connection->getSchemaBuilder();

        return $builder->hasTable(DatabaseScopeRegistry::TABLE)
            && $builder->hasTable(DatabasePlaneRegistry::PLANE_TABLE)
            && $builder->hasTable(DatabasePlaneRegistry::NODE_TABLE);
    }
}
