<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * What a failure of the database is, the one place of the package that decides it: by the SQLSTATE and the driver's own
 * code, never by the words of a query. A QueryException's message carries the query with its values in it, and a value
 * may hold any word.
 *
 * @internal
 */
final class DatabaseFailure
{
    /** The database itself ended the transaction, because of another one: the same work may pass at once. */
    public static function isCollision(Throwable $failure): bool
    {
        $found = self::read($failure);

        // 1020: the record has changed since it was read (MariaDB); 1213: a deadlock; 1614: a deadlock of an XA transaction.
        return $found !== null && (in_array($found['state'], ['40001', '40P01'], true) || in_array($found['code'], [1020, 1213, 1614], true));
    }

    /** Another transaction holds what this one needs: a collision, a wait for a lock that ran out, a locked database. */
    public static function isBusy(Throwable $failure): bool
    {
        $found = self::read($failure);

        // 1205: a wait for a lock ran out; 3572: NOWAIT.
        return $found !== null && (self::isCollision($failure) || $found['state'] === '55P03' || in_array($found['code'], [1205, 3572], true)
            || in_array(self::sqlite($found), [5, 6], true));
    }

    /** A value two rows may not share. */
    public static function isUnique(Throwable $failure): bool
    {
        $found = self::read($failure);

        return $found !== null && ($found['state'] === '23505' || in_array($found['code'], [1062, 1586], true)
            // SQLite's extended codes of a primary and a unique key; without them its own words name the constraint.
            || (self::sqlite($found) === 19 && (in_array($found['code'], [1555, 2067], true) || str_starts_with($found['words'], 'UNIQUE constraint failed:'))));
    }

    /** The failure as it may be kept and logged: its codes, without the query, its values and the driver's words. */
    public static function withoutQuery(Throwable $failure): PDOException
    {
        $found = self::read($failure) ?? ['state' => '', 'code' => 0];
        $safe = new PDOException(sprintf('SQLSTATE[%s]: %d', $found['state'] === '' ? 'HY000' : $found['state'], $found['code']));
        $safe->errorInfo = [$found['state'], $found['code'], ''];

        return $safe;
    }

    /** @param array{state: string, code: int, words: string} $found the primary code of SQLite, or 0 for another database */
    private static function sqlite(array $found): int
    {
        if (in_array($found['code'], [1555, 2067], true)) {
            return 19;
        }

        // MySQL's and MariaDB's codes begin at 1000; PostgreSQL's driver says 7 with a SQLSTATE of its own.
        return $found['code'] > 0 && $found['code'] < 1000 && in_array($found['state'], ['', 'HY000', '23000'], true) ? $found['code'] & 0xFF : 0;
    }

    /**
     * What the driver said of the failure, or of the one that caused it; null when no database is in it.
     *
     * @return array{state: string, code: int, words: string}|null
     */
    private static function read(Throwable $failure): ?array
    {
        $driver = null;
        $deadlock = false;
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DeadlockException) {
                // Laravel's own: the codes are those of its cause, and without one it still says what happened.
                $deadlock = $cause->getPrevious() === null;
            } elseif ($cause instanceof PDOException && !$cause instanceof QueryException) {
                $driver = $cause;
            }
        }
        if ($driver === null) {
            return $deadlock ? ['state' => '40001', 'code' => 0, 'words' => ''] : null;
        }
        $info = $driver->errorInfo;
        if (is_array($info) && ($info[0] ?? '') !== '') {
            return ['state' => (string) $info[0], 'code' => (int) ($info[1] ?? 0), 'words' => (string) ($info[2] ?? '')];
        }
        // No codes beside it: the driver's message begins with them, «SQLSTATE[40001]: Serialization failure: 1213 …».
        if (preg_match('/\ASQLSTATE\[(\w{5})\](?: \[\d+\])?: (?:[A-Za-z ]+: )?(\d+) (.*)\z/s', $driver->getMessage(), $said) === 1) {
            return ['state' => $said[1], 'code' => (int) $said[2], 'words' => $said[3]];
        }
        $code = (string) $driver->getCode();

        return ['state' => preg_match('/\A[0-9A-Z]{5}\z/', $code) === 1 ? $code : '', 'code' => 0, 'words' => ''];
    }
}
