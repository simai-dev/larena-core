<?php

declare(strict_types=1);

namespace Larena\Core\Enums;

/**
 * Who reads a space's published pages (stage «Э1», core TZ core.scope_model): everyone, every visitor account of the
 * site, or only the space's members. A space with none set reads as Members: a space is closed until it is opened.
 */
enum SpaceReading: string
{
    case Public = 'public';
    case SignedIn = 'signed_in';
    case Members = 'members';
}
