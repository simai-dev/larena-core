<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Exceptions\SiteCreationRejected;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Site\SiteScopes;

// Two people make a site at one moment. The one the database ended is told that nothing was made and may ask again, or
// that the key is taken by now; the refusal holds the codes of the failure and no value. What the failure is, its codes
// say, not its words: a name may hold any.

const NAME = 'Deadlock found when trying to get lock; 1062 Duplicate entry; database is locked';

$connection = larena_core_scope_plane_connection();
$scopes = new DatabaseScopeRegistry($connection, static function (ScopeRef $site, string $actor) use ($connection): void {
    $connection->table('larena_core_scope_memberships')->insert(['scope_ref' => 'site:main', 'subject_ref' => 'service:of-' . $site->identifier, 'status' => 'active', 'created_by' => $actor]);
});
$sites = new SiteScopes($scopes, $connection);
$scopes->create(ScopeRef::parse('site:main'), 'Main', 'core.install');

/** @var ArrayObject<string, mixed> $fault */
$fault = new ArrayObject(['at' => '', 'info' => null, 'first' => null]);
$connection->beforeExecuting(static function (string $sql, array $bindings, Connection $connection) use ($fault): void {
    if ($fault['at'] !== '' && str_starts_with($sql, $fault['at'])) {
        $fault['at'] = '';
        $driver = new PDOException('SQLSTATE[' . $fault['info'][0] . ']: Some words: ' . $fault['info'][1] . ' ' . $fault['info'][2]);
        $driver->errorInfo = $fault['info'];
        throw new QueryException('test', $sql, $bindings, $driver);
    }
});
$caught = static function (Closure $write): Throwable {
    try {
        $write();
    } catch (Throwable $failure) {
        return $failure;
    }
    throw new LogicException('the site was made');
};
$with = static function (string $at, array $info, Closure $write) use ($fault, $caught): Throwable {
    [$fault['at'], $fault['info']] = [$at, $info];
    $failure = $caught($write);
    assert($fault['at'] === '', 'the write did not reach ' . $at);

    return $failure;
};

$member = 'insert into "larena_core_scope_memberships"';
$scope = 'insert into "larena_core_scopes"';
$alias = 'update "larena_core_scopes"';
$busy = [
    ['23000', 1062, "Duplicate entry 'site:main-service:secret' for key 'PRIMARY'"], // the other wrote the same service first
    ['23505', 7, 'ERROR: duplicate key value'],
    ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
    ['40P01', 7, 'ERROR: deadlock detected'],
    ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'],
    ['HY000', 5, 'database is locked'],
];
foreach ([$member, $scope, $alias] as $at) {
    foreach ($busy as $info) {
        $what = $at . ', ' . $info[1];
        $refusal = $with($at, $info, static fn () => $sites->create('shop', NAME, 'user:admin_identity:7'));
        assert($refusal instanceof SiteCreationRejected && $refusal->reasonCode === SiteCreationRejected::BUSY, $what . ': ' . $refusal::class . ' ' . $refusal->getMessage());
        $cause = $refusal->getPrevious();
        assert($cause instanceof PDOException && !$cause instanceof QueryException && $cause->getPrevious() === null && $cause->errorInfo === [$info[0], $info[1], ''], $what);
        foreach ([NAME, 'Duplicate entry', 'secret', 'insert into', 'update "', 'admin_identity:7'] as $private) {
            assert(!str_contains($refusal->getMessage() . $cause->getMessage(), $private), $what . ' repeats ' . $private);
        }
        assert($connection->transactionLevel() === 0 && !$scopes->exists('site:shop') && $connection->table('larena_core_scope_memberships')->where('subject_ref', 'service:of-shop')->doesntExist(), $what);
    }
}

// The registry itself, as the operation and the older references ask it.
foreach (['create' => static fn () => $scopes->create(ScopeRef::parse('site:shop'), NAME, 'user:admin_identity:7'),
    'older' => static fn () => $scopes->siteForLegacyRef('scope:shop', 'user:admin_identity:7')] as $what => $write) {
    $refusal = $with($scope, $busy[2], $write);
    assert($refusal instanceof ScopeBoundaryViolation && $refusal->reasonCode === ScopeBoundaryViolation::BUSY, $what);
}

// The very site the other person made: its key is taken, there is nothing to repeat.
$first = static function () use ($connection, $caught): Throwable {
    $other = new ArrayObject(['made' => false]);
    $registry = new DatabaseScopeRegistry($connection, static function () use ($connection, $other): void {
        if (!$other['made']) {
            $other['made'] = true;
            // Stands for the row another connection has just committed: it is there after this transaction is taken back.
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $connection->table('larena_core_scopes')->insert(['scope_ref' => 'site:twin', 'kind' => 'site', 'identifier' => 'twin', 'name' => 'Twin', 'status' => 'active', 'created_by' => 'user:other']);
            $connection->beginTransaction();
            $connection->beginTransaction();
        }
    });

    return $caught(static fn () => (new SiteScopes($registry, $connection))->create('twin', 'Twin', 'user:admin_identity:7'));
};
$refusal = $first();
assert($refusal instanceof SiteCreationRejected && $refusal->reasonCode === SiteCreationRejected::KEY_TAKEN, $refusal::class . ' ' . $refusal->getMessage());

// Any other failure is no one's hurry: it goes on as it was, also when a name reads like one.
$broken = $with($scope, ['HY000', 1030, 'Got error 28 from storage engine'], static fn () => $sites->create('shop', NAME, 'user:admin_identity:7'));
assert($broken instanceof PDOException, $broken::class);

// Within a larger transaction the failure reaches the one who opened it, as the database gave it.
$inside = $with($scope, $busy[2], static fn () => $connection->transaction(static fn () => $sites->create('shop', 'Shop', 'user:admin_identity:7')));
assert($inside instanceof PDOException && !$scopes->exists('site:shop'), $inside::class);

assert($sites->create('shop', NAME, 'user:admin_identity:7')->dataRef() === 'scope:shop', 'the same request passes when it is repeated');

echo "SiteCreationAtOneMomentTest passed.\n";
