<?php

declare(strict_types=1);

namespace Larena\Core\Contracts;

use Larena\Core\Scope\ScopeRef;

/**
 * A scope's name, as people see it in lists (a site's «Название»). The reference stays: only the words change
 * (stands 05.12: site:main on docara named «Docara» so the owner knows it in the list of sites).
 */
interface ScopeNames
{
    public const MAX_LENGTH = 191;

    /** The scope with its new name; a live scope only, the name trimmed, 1–191 characters with no control characters. */
    public function rename(ScopeRef $ref, string $name, string $actorId, ?string $correlationId = null): ScopeRecord;
}
