<?php

declare(strict_types=1);

namespace Larena\Core\Contracts;

/**
 * A first-run step with work that can only be done once the first run has committed (a table is made outside a
 * transaction, say). The installation stands when that work fails, so the step says here what is left undone, and the
 * first run hands it on: in its answer (FirstRunContext::unfinished()) and in its marker, for the check of the installation.
 */
interface FirstRunFollowUps
{
    /** @return array<string, string> what the last first run left undone: a code ([a-z][a-z0-9_.]*) => a sentence in the current locale, with what to do */
    public function unfinished(): array;
}
