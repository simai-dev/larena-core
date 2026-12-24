<?php

declare(strict_types=1);

use Larena\Core\Runtime\OperationFailureLog;

require_once __DIR__.'/../../src/Runtime/OperationFailureLog.php';

function assertFailureLog(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// A driver's error under one that carries the query, as a database layer throws it.
$refused = static function (string $state, int $code): RuntimeException {
    $driver = new PDOException("SQLSTATE[$state]: refused for ivan.petrov@example.test");
    $driver->errorInfo = [$state, $code, 'refused for ivan.petrov@example.test'];

    return new RuntimeException('insert into "people" values (ivan.petrov@example.test)', 0, $driver);
};
$lines = [];
$log = new OperationFailureLog(static function (string $event, array $fields) use (&$lines): void { $lines[] = [$event, $fields]; });

$log->write($refused('HY000', 5), 'access', 'probe.save', 'run-1', 'request-1');
assertFailureLog($lines === [['operation_failed', ['error' => RuntimeException::class, 'cause' => PDOException::class, 'sqlstate' => 'HY000', 'code' => 5,
    'at' => 'access', 'operation' => 'probe.save', 'request_id' => 'request-1', 'correlation_id' => 'run-1']]], 'The line holds classes, codes and ids: '.json_encode($lines));

// The same trouble met again by the same run is one line; another trouble, or another run, is its own.
$log->write($refused('HY000', 5), 'audit', 'probe.save', 'run-1', 'request-1');
assertFailureLog(count($lines) === 1, 'One line for one trouble of one run.');
$log->write($refused('HY000', 1), 'audit', 'probe.save', 'run-1', 'request-1');
$log->write($refused('HY000', 5), 'access', 'probe.save', 'run-2');
assertFailureLog(array_map(static fn (array $line): array => [$line[1]['code'], $line[1]['correlation_id'], $line[1]['request_id']], array_slice($lines, 1)) === [[1, 'run-1', 'request-1'], [5, 'run-2', null]], 'Another trouble and another run are told.');

// Without a database there are no codes; what a driver puts in place of a state is not repeated.
$log->write(new DomainException('ivan.petrov@example.test'), 'handler', 'probe.save', 'run-3');
$odd = new PDOException('gone');
$odd->errorInfo = ['ivan.petrov@example.test', 'x', null];
$log->write($odd, 'transaction', 'probe.save', 'run-3');
assertFailureLog(array_map(static fn (array $line): array => [$line[1]['cause'], $line[1]['sqlstate'], $line[1]['code']], array_slice($lines, 3)) === [[null, null, null], [null, '', 0]], 'Codes only of a database.');
assertFailureLog(!str_contains((string) json_encode($lines), 'petrov') && !str_contains((string) json_encode($lines), 'insert into'), 'Neither a value nor a query.');

(new OperationFailureLog(static fn () => throw new RuntimeException('disk full')))->write($odd, 'handler', 'probe.save', 'run-4');
(new OperationFailureLog(null))->write($odd, 'handler', 'probe.save', 'run-4');

echo "OperationFailureLogTest passed.\n";
