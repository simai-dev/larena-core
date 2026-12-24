<?php

declare(strict_types=1);

namespace Larena\Core\Contracts;

use Larena\Core\Scope\ScopeRef;

/**
 * What another package writes down before one more site is made: the owner of memberships and roles binds it, core calls
 * it. The scope registry asks it for every new site, whoever makes one (a screen, an operation, a command, an older
 * reference), after the site was found acceptable and before it is stored, in one transaction with it: what is thrown
 * here leaves no site behind. Other scopes are not told of. Nothing bound: a site is made as it is.
 */
interface BeforeNewSite
{
    public function beforeNewSite(ScopeRef $site, string $actorId): void;
}
