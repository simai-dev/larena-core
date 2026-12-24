<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use Closure;
use PDOException;
use Throwable;

/**
 * The trace of a failure of an operation in the application's log: the class of the error and of what is under it, the
 * database's own codes, where it was met, the operation and the ids of the run and of the request.
 *
 * Never the error itself nor its message: a database error's message carries the query with its values.
 *
 * The same trouble of the database often meets one run several times (the access check, then the audit): it leaves one
 * line per run. A log that cannot be written changes nothing for the caller.
 */
final class OperationFailureLog
{
    private string $run = '';

    /** @var array<string, true> the database's codes already written for the run */
    private array $written = [];

    /** @param (Closure(string, array<string, int|string|null>): void)|null $log writes a line to the application's log */
    public function __construct(private readonly ?Closure $log, private readonly string $event = 'operation_failed')
    {
    }

    public function write(Throwable $failure, string $at, string $operation, string $correlationId, ?string $requestId = null): void
    {
        if ($this->log === null) {
            return;
        }
        $cause = $failure->getPrevious();
        while ($cause?->getPrevious() !== null) {
            $cause = $cause->getPrevious();
        }
        $codes = self::codes($failure);
        if ($this->run !== $correlationId) {
            [$this->run, $this->written] = [$correlationId, []];
        }
        if ($codes !== null) {
            $same = $codes['sqlstate'] . ':' . $codes['code'];
            if (isset($this->written[$same])) {
                return;
            }
            $this->written[$same] = true;
        }
        try {
            ($this->log)($this->event, [
                'error' => $failure::class,
                'cause' => $cause !== null ? $cause::class : null,
                'sqlstate' => $codes['sqlstate'] ?? null,
                'code' => $codes['code'] ?? null,
                'at' => $at,
                'operation' => $operation,
                'request_id' => $requestId,
                'correlation_id' => $correlationId,
            ]);
        } catch (Throwable) {
        }
    }

    /** @return array{sqlstate: string, code: int}|null what the driver itself said, by the deepest of its errors; null without a database */
    private static function codes(Throwable $failure): ?array
    {
        $found = null;
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                $state = (string) ($cause->errorInfo[0] ?? $cause->getCode());
                $code = $cause->errorInfo[1] ?? 0;
                // The state is a code of five signs; anything else there is not the driver's and is not repeated.
                $found = ['sqlstate' => preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 ? $state : '', 'code' => is_numeric($code) ? (int) $code : 0];
            }
        }

        return $found;
    }
}
