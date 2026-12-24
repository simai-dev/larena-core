<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Larena\Core\Contracts\FirstRunContributor;
use Larena\Core\Contracts\FirstRunOptions;
use Larena\Core\FirstRun\FirstRunAvailability;
use Larena\Core\FirstRun\FirstRunContext;
use Larena\Core\FirstRun\FirstRunCoordinator;
use Larena\Core\FirstRun\FirstRunPayload;
use Larena\Core\FirstRun\FirstRunValidationFailed;

/** @phpstan-impure */
function first_run_availability(FirstRunCoordinator $coordinator): string
{
    return $coordinator->availability()->state;
}

/** @phpstan-impure */
function first_run_table_count($connection, string $table): int
{
    return $connection->table($table)->count();
}

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$connection->getSchemaBuilder()->create('larena_install_state', static function (Blueprint $table): void {
    $table->id();
    $table->string('state_key')->unique();
    $table->string('state_status');
    $table->string('launch_record_id')->nullable();
    $table->string('evidence_path')->nullable();
    $table->json('payload')->nullable();
    $table->timestamps();
});
$connection->getSchemaBuilder()->create('first_run_test_steps', static function (Blueprint $table): void {
    $table->string('step')->primary();
});

$payload = new FirstRunPayload('Administrator', 'admin@example.test', 'Strong-password!', 'Starter site', 'en', 'UTC');
$make = static function (string $id, int $priority, string $state = FirstRunContributor::STATE_EMPTY, bool $fail = false) use ($connection): FirstRunContributor {
    return new class($id, $priority, $state, $fail, $connection) implements FirstRunContributor {
        public function __construct(
            private string $step,
            private int $order,
            private string $currentState,
            private bool $fail,
            private $connection,
        ) {
        }
        public function id(): string { return $this->step; }
        public function priority(): int { return $this->order; }
        public function validate(FirstRunPayload $payload): array { return $payload->siteName === '' ? ['site_name' => 'required'] : []; }
        public function state(): string { return $this->currentState; }
        public function apply(FirstRunPayload $payload, FirstRunContext $context): FirstRunContext
        {
            $this->connection->table('first_run_test_steps')->insert(['step' => $this->step]);
            if ($this->fail) {
                throw new RuntimeException('injected');
            }
            return $context->with($this->step . '.done', 1);
        }
    };
};

$coordinator = new FirstRunCoordinator($connection, [$make('site', 300), $make('auth', 100), $make('setting', 200)]);
assert(first_run_availability($coordinator) === FirstRunAvailability::AVAILABLE);
$result = $coordinator->bootstrap($payload);
assert($result->integer('auth.done') === 1);
assert($connection->table('first_run_test_steps')->orderByRaw('rowid')->pluck('step')->all() === ['auth', 'setting', 'site']);
assert(first_run_availability($coordinator) === FirstRunAvailability::COMPLETED);

$connection->table('larena_install_state')->delete();
$connection->table('first_run_test_steps')->delete();
$failing = new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200, fail: true), $make('site', 300)]);
try {
    $failing->bootstrap($payload);
    throw new LogicException('Injected failure must escape.');
} catch (RuntimeException $exception) {
    assert($exception->getMessage() === 'injected');
}
assert(first_run_table_count($connection, 'first_run_test_steps') === 0);
assert(first_run_table_count($connection, 'larena_install_state') === 0);

try {
    $coordinator = new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200)]);
    throw new RuntimeException('Missing contributor must fail closed.');
} catch (LogicException) {
}

$invalid = new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $make('site', 300)]);
try {
    $invalid->bootstrap(new FirstRunPayload('Admin', 'admin@example.test', 'Strong-password!', '', 'en', 'UTC'));
    throw new RuntimeException('Validation must fail.');
} catch (FirstRunValidationFailed $exception) {
    assert(isset($exception->errors['site_name']));
}
assert(first_run_table_count($connection, 'first_run_test_steps') === 0);

// Content is no longer a first-run step. A composition that still names it is
// refused, exactly as one that omits a step is: the set is exact.
try {
    new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $make('content', 300)]);
    throw new RuntimeException('A composition naming content must fail closed.');
} catch (LogicException $exception) {
    assert(str_contains($exception->getMessage(), 'auth, setting and site'));
}

// The product declares its steps (owner decision 2026-10-29). The default is the
// Larena CMS composition, which still needs the starter site.
assert((new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $make('site', 300)]))->steps() === ['auth', 'setting', 'site']);
try {
    new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200)], FirstRunCoordinator::DEFAULT_STEPS);
    throw new RuntimeException('The CMS composition without site must fail closed.');
} catch (LogicException $exception) {
    assert(str_contains($exception->getMessage(), 'auth, setting and site'));
}

// A product without storage (a hosting panel) declares auth and setting and
// completes its first run with those two steps only.
$connection->table('larena_install_state')->delete();
$connection->table('first_run_test_steps')->delete();
$panel = new FirstRunCoordinator($connection, [$make('setting', 200), $make('auth', 100)], ['auth', 'setting']);
assert($panel->steps() === ['auth', 'setting']);
assert(first_run_availability($panel) === FirstRunAvailability::AVAILABLE);
$panelResult = $panel->bootstrap($payload);
assert($panelResult->integer('auth.done') === 1 && $panelResult->integer('setting.done') === 1);
assert($connection->table('first_run_test_steps')->orderByRaw('rowid')->pluck('step')->all() === ['auth', 'setting']);
assert(first_run_availability($panel) === FirstRunAvailability::COMPLETED);
$marker = $connection->table('larena_install_state')->where('state_key', 'first_run_site')->first();
assert($marker !== null && json_decode((string) $marker->payload, true) === ['contributors' => ['auth', 'setting']]);

// Its set is exact too: an installed site step it did not declare is refused.
try {
    new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $make('site', 300)], ['auth', 'setting']);
    throw new RuntimeException('An undeclared installed step must fail closed.');
} catch (LogicException $exception) {
    assert(str_contains($exception->getMessage(), 'exact auth and setting contributors'));
}

// Declared steps are distinct ids and always include the first administrator.
foreach ([[], ['setting'], ['auth', 'auth'], ['auth', ''], ['auth', 7], ['b' => 'auth'], 'auth'] as $declared) {
    try {
        FirstRunCoordinator::declaredSteps($declared);
        throw new RuntimeException('Invalid declared steps must fail closed: ' . json_encode($declared));
    } catch (LogicException) {
    }
}
assert(FirstRunCoordinator::declaredSteps(['auth']) === ['auth']);

// A step may offer options beside the form (owner decision 2026-10-29: «Установить демо-данные» of the site step).
// Each is off unless the person turns it on; the coordinator lists them in step order and refuses a key offered twice.
$offering = static function (FirstRunContributor $step, array $options): FirstRunContributor {
    return new class($step, $options) implements FirstRunContributor, FirstRunOptions {
        /** @param array<string, string> $offered */
        public function __construct(private FirstRunContributor $step, private array $offered) {}
        public function id(): string { return $this->step->id(); }
        public function priority(): int { return $this->step->priority(); }
        public function validate(FirstRunPayload $payload): array { return $this->step->validate($payload); }
        public function state(): string { return $this->step->state(); }
        public function apply(FirstRunPayload $payload, FirstRunContext $context): FirstRunContext { return $this->step->apply($payload, $context); }
        public function options(): array { return $this->offered; }
    };
};
$withOptions = new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $offering($make('site', 300), ['demo_data' => 'Install demo data'])]);
assert($withOptions->options() === ['demo_data' => 'Install demo data']);
assert((new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $make('site', 300)]))->options() === []);
foreach ([['Demo' => 'Bad key'], ['demo_data' => 'Twice']] as $bad) {
    try {
        (new FirstRunCoordinator($connection, [$offering($make('auth', 100), ['demo_data' => 'Once']), $make('setting', 200), $offering($make('site', 300), $bad)]))->options();
        throw new RuntimeException('Invalid first-run options must fail closed: ' . json_encode($bad));
    } catch (LogicException) {
    }
}
assert(!$payload->option('demo_data'));
assert((new FirstRunPayload('Administrator', 'admin@example.test', 'Strong-password!', 'Starter site', 'en', 'UTC', ['demo_data' => true]))->option('demo_data'));

// Work after the commit that failed is told: in the answer, with its words, and in the marker, for the installation's check.
$connection->table('larena_install_state')->delete();
$connection->table('first_run_test_steps')->delete();
$afterwards = static fn (array $left): FirstRunContributor => new class($left) implements FirstRunContributor, Larena\Core\Contracts\FirstRunFollowUps {
    /** @param array<string, string> $left */
    public function __construct(private array $left) {}
    public function id(): string { return 'site'; }
    public function priority(): int { return 300; }
    public function validate(FirstRunPayload $payload): array { return []; }
    public function state(): string { return self::STATE_EMPTY; }
    public function apply(FirstRunPayload $payload, FirstRunContext $context): FirstRunContext { return $context->with('site.done', 1); }
    public function unfinished(): array { return $this->left; }
};
foreach ([['site.pages' => 'The pages were not made.'], []] as $left) {
    $connection->table('larena_install_state')->delete();
    $told = new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $afterwards($left)]);
    $before = $told->leftUndone();
    $connection->table('first_run_test_steps')->delete();
    $context = $told->bootstrap($payload);
    assert($context->unfinished() === $left && $context->integer('site.done') === 1 && [$before, $told->leftUndone()] === [null, array_keys($left)]);
    assert($told->availability()->state === FirstRunAvailability::COMPLETED, 'the installation stands');
}
// A first run whose steps have no such work says nothing of it, as an older version's did.
$connection->table('larena_install_state')->delete();
$connection->table('first_run_test_steps')->delete();
$plain = new FirstRunCoordinator($connection, [$make('auth', 100), $make('setting', 200), $make('site', 300)]);
assert($plain->bootstrap($payload)->unfinished() === [] && $plain->leftUndone() === null);

echo "First-run coordinator contract passed.\n";
