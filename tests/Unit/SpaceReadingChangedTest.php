<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/scope-plane-schema.php';

use Illuminate\Container\Container;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Events\SpaceReadingChanged;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;

// Who reads a space changed: told once, after commit, by another reading and by an archive; never when the reading stays,
// for a change rolled back, or for a scope that is no space.

$previousContainer = Container::getInstance();
try {
    $container = new Container();
    Container::setInstance($container);
    $events = new Dispatcher($container);
    $container->instance('events', $events);
    /** @var ArrayObject<int, array{scope_ref: string}> $heard */
    $heard = new ArrayObject();
    $events->listen(SpaceReadingChanged::class, static function (SpaceReadingChanged $event) use ($heard): void {
        $heard->append($event->toArray());
    });
    $expect = static function (int $times, string $what) use ($heard): void {
        $got = $heard->exchangeArray([]);
        if ($got !== array_fill(0, $times, ['scope_ref' => 'space:handbook'])) {
            fwrite(STDERR, $what . ': ' . json_encode($got) . PHP_EOL);
            exit(1);
        }
    };

    $connection = larena_core_scope_plane_connection();
    $connection->setTransactionManager(new DatabaseTransactionsManager());
    $scopes = new DatabaseScopeRegistry($connection);
    $site = ScopeRef::of(ScopeKind::Site, 'main');
    $scopes->create($site, 'Main site', 'actor:installer');
    $space = ScopeRef::of(ScopeKind::Space, 'handbook');
    $scopes->create($space, 'Handbook', 'actor:admin', $site);
    $expect(0, 'a space made is told by whoever makes it');

    $scopes->setSpaceReading($space, SpaceReading::Public);
    $heard->exchangeArray([]);
    $scopes->setSpaceReading($space, SpaceReading::Members);
    $expect(1, 'another reading');
    $scopes->setSpaceReading($space, SpaceReading::Members, 'docs');
    $expect(0, 'the same reading with another profile');

    $connection->transaction(static function () use ($scopes, $space, $heard): void {
        $scopes->setSpaceReading($space, SpaceReading::SignedIn);
        if (count($heard) !== 0) {
            fwrite(STDERR, 'told before the commit' . PHP_EOL);
            exit(1);
        }
    });
    $expect(1, 'a reading changed in a transaction');
    try {
        $connection->transaction(static function () use ($scopes, $space): void {
            $scopes->setSpaceReading($space, SpaceReading::Public);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    $scopes->forget();
    $expect(0, 'a reading rolled back');

    $scopes->archive($space, 'actor:admin');
    $expect(1, 'an archive');
    $scopes->archive($space, 'actor:admin');
    $expect(0, 'an archive again');
    $scopes->archive($site, 'actor:admin');
    $expect(0, 'a site archived');
} finally {
    Container::setInstance($previousContainer);
}

echo "Space reading changed passed.\n";
