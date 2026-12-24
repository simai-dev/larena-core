<?php

declare(strict_types=1);

namespace Larena\Core\Exceptions;

use InvalidArgumentException;
use Throwable;

/** A new site was refused. The code (`site_*`) is stable and safe to show. */
final class SiteCreationRejected extends InvalidArgumentException
{
    public const KEY_INVALID = 'site_key_invalid';
    public const KEY_TAKEN = 'site_key_taken';
    public const NAME_INVALID = 'site_name_invalid';
    /** Nothing was written: the sites are being changed at the same moment. The same request may be sent again as it is. */
    public const BUSY = 'site_busy';

    public function __construct(public readonly string $reasonCode, ?Throwable $previous = null)
    {
        parent::__construct($reasonCode, 0, $previous);
    }
}
