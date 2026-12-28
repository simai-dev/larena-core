<?php

declare(strict_types=1);

namespace Larena\Core\Events;

/**
 * Who reads a space's published pages changed: its reading was set to another one, or the space was archived and its
 * pages are read by nobody. Dispatched once, after the change is committed; never for a change that was rolled back,
 * and never when the reading stays as it was. Whoever keeps something by who reads a page (a file, a cache) looks at
 * the space again.
 */
final readonly class SpaceReadingChanged
{
    public function __construct(public string $scopeRef)
    {
    }

    /** @return array{scope_ref:string} */
    public function toArray(): array
    {
        return ['scope_ref' => $this->scopeRef];
    }
}
