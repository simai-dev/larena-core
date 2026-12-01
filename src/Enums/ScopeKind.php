<?php

declare(strict_types=1);

namespace Larena\Core\Enums;

enum ScopeKind: string
{
    case Site = 'site';
    case Organization = 'organization';
    /**
     * A closed part of a site with its own members and roles (stage «Э1», owner 2026-12-01): the root of a subtree of
     * the site's pages, always inside a site. Its members' roles are node grants (larena/access).
     */
    case Space = 'space';

    public function acceptsParent(?self $parent): bool
    {
        return match ($this) {
            self::Organization => $parent === null,
            self::Site => $parent === null || $parent === self::Organization,
            self::Space => $parent === self::Site,
        };
    }
}
