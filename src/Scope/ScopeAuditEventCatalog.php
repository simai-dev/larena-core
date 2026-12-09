<?php

declare(strict_types=1);

namespace Larena\Core\Scope;

/**
 * Audit event names for scope mutations. Core emits sanitized events: actor,
 * scope reference and correlation id only.
 */
final class ScopeAuditEventCatalog
{
    public const CREATED = 'core.scope.created';
    public const ARCHIVED = 'core.scope.archived';
    public const RESTORED = 'core.scope.restored';
    public const SPACE_UPDATED = 'core.scope.space.updated';
    public const MEMBERSHIP_ASSIGNED = 'core.scope.membership.assigned';
    public const MEMBERSHIP_REVOKED = 'core.scope.membership.revoked';
    public const DEFAULT_CHANGED = 'core.scope.default.changed';
    public const RESOURCE_BOUND = 'core.scope.resource.bound';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::CREATED, self::ARCHIVED, self::RESTORED, self::SPACE_UPDATED, self::MEMBERSHIP_ASSIGNED, self::MEMBERSHIP_REVOKED, self::DEFAULT_CHANGED, self::RESOURCE_BOUND];
    }
}
