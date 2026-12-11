<?php

declare(strict_types=1);

namespace Larena\Core\Enums;

/**
 * The channels an operation may be called through, as its `transports` in the package's operations.yaml list them
 * (owner 2026-12-09, core.operation_transport). With none listed an operation is `local` only: closed outward.
 *
 * - `local`: in this installation's own code (the admin, a console command, a job);
 * - `network`: from another node of the installation's cluster (ResolvingTransportResolver);
 * - `rest`: over Larena REST (larena/rest routes only operations that list it);
 * - `mcp`: over the MCP gateway;
 * - `queue`: as a job of the queue.
 *
 * A channel opens a door, not a right: Access decides for the caller on top of it.
 */
enum TransportKind: string
{
    case Local = 'local';
    case Network = 'network';
    case Rest = 'rest';
    case Mcp = 'mcp';
    case Queue = 'queue';

    /** Whether the channel reaches the operation from outside the installation (rest, mcp). */
    public function isOutward(): bool
    {
        return $this === self::Rest || $this === self::Mcp;
    }
}
