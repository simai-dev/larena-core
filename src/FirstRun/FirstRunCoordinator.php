<?php

declare(strict_types=1);

namespace Larena\Core\FirstRun;

use Illuminate\Database\Connection;
use Larena\Core\Contracts\FirstRunContributor;
use Larena\Core\Contracts\FirstRunFollowUps;
use Larena\Core\Contracts\FirstRunOptions;

final readonly class FirstRunCoordinator
{
    private const STATE_KEY = 'first_run_site';

    /** In the marker's payload: the codes of what the first run left undone after it committed; absent before 2026-12-23. */
    public const UNFINISHED = 'unfinished';

    /**
     * The Larena CMS first run: the first administrator, the settings and the
     * starter site (Storage writes it). A product that declares no steps of its
     * own gets these (larena-core.first_run.steps).
     */
    public const DEFAULT_STEPS = ['auth', 'setting', 'site'];

    /** @var list<FirstRunContributor> */
    private array $contributors;

    /** @var list<string> */
    private array $steps;

    /**
     * The product declares its first-run steps, in order (owner decision 2026-10-29:
     * a hosting panel runs auth and setting, the CMS adds site). The installed
     * contributors must match them exactly: an install that can be configured into
     * an incomplete state eventually is one, and the failure would surface later as
     * missing data rather than as a refusal here. The first administrator (auth) is
     * always a step.
     *
     * @param iterable<FirstRunContributor> $contributors
     * @param list<string> $steps
     */
    public function __construct(private Connection $connection, iterable $contributors, array $steps = self::DEFAULT_STEPS)
    {
        $this->steps = self::declaredSteps($steps);

        $resolved = is_array($contributors) ? $contributors : iterator_to_array($contributors, false);
        usort($resolved, static fn (FirstRunContributor $left, FirstRunContributor $right): int => $left->priority() <=> $right->priority());

        $ids = array_map(static fn (FirstRunContributor $contributor): string => $contributor->id(), $resolved);
        if ($ids !== $this->steps) {
            throw new \LogicException('First-run composition requires the exact ' . self::sentence($this->steps) . ' contributors.');
        }

        $this->contributors = $resolved;
    }

    /**
     * The steps a product declares (larena-core.first_run.steps): a list of distinct
     * step ids that names auth. Anything else is refused.
     *
     * @return list<string>
     */
    public static function declaredSteps(mixed $steps): array
    {
        if (!is_array($steps) || !array_is_list($steps) || $steps === []) {
            throw new \LogicException('First-run steps must be a non-empty list of step ids.');
        }
        $declared = [];
        foreach ($steps as $step) {
            if (!is_string($step) || preg_match('/^[a-z][a-z0-9_]*$/', $step) !== 1 || in_array($step, $declared, true)) {
                throw new \LogicException('First-run steps must be distinct step ids.');
            }
            $declared[] = $step;
        }
        if (!in_array('auth', $declared, true)) {
            throw new \LogicException('First-run steps must include auth: the first administrator.');
        }

        return $declared;
    }

    /** @return list<string> */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * The options the steps offer (FirstRunOptions), in step order: key => label.
     * Each is off until the person turns it on. A key is offered by one step only.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];
        foreach ($this->contributors as $contributor) {
            if (!$contributor instanceof FirstRunOptions) {
                continue;
            }
            foreach ($contributor->options() as $key => $label) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1 || isset($options[$key])) {
                    throw new \LogicException('First-run options must be distinct option keys.');
                }
                $options[$key] = $label;
            }
        }

        return $options;
    }

    /** @param list<string> $steps */
    private static function sentence(array $steps): string
    {
        $last = array_pop($steps) ?? '';

        return $steps === [] ? $last : implode(', ', $steps) . ' and ' . $last;
    }

    public function availability(): FirstRunAvailability
    {
        if (!$this->connection->getSchemaBuilder()->hasTable('larena_install_state')) {
            return new FirstRunAvailability(FirstRunAvailability::SCHEMA_MISSING, 'first_run_schema_missing');
        }

        $marker = $this->connection->table('larena_install_state')->where('state_key', self::STATE_KEY)->first();
        if ($marker !== null) {
            return new FirstRunAvailability(
                (string) $marker->state_status === 'completed' ? FirstRunAvailability::COMPLETED : FirstRunAvailability::INCOMPATIBLE_PARTIAL,
                (string) $marker->state_status === 'completed' ? 'first_run_completed' : 'first_run_marker_incomplete',
            );
        }

        $states = [];
        foreach ($this->contributors as $contributor) {
            $state = $contributor->state();
            if (!in_array($state, [FirstRunContributor::STATE_EMPTY, FirstRunContributor::STATE_INITIALIZED, FirstRunContributor::STATE_PARTIAL], true)) {
                throw new \LogicException('First-run contributor returned an invalid state.');
            }
            $states[$contributor->id()] = $state;
        }

        if ($states['auth'] === FirstRunContributor::STATE_INITIALIZED) {
            return new FirstRunAvailability(FirstRunAvailability::EXISTING_INSTALL, 'first_run_existing_administrator');
        }
        if (array_filter($states, static fn (string $state): bool => $state !== FirstRunContributor::STATE_EMPTY) !== []) {
            return new FirstRunAvailability(FirstRunAvailability::INCOMPATIBLE_PARTIAL, 'first_run_partial_owner_state');
        }

        return new FirstRunAvailability(FirstRunAvailability::AVAILABLE, 'first_run_available');
    }

    /**
     * The codes of what this installation's first run left undone (FirstRunFollowUps), an empty list when nothing; null when
     * there was no first run here or it was one of a version that did not say.
     *
     * @return list<string>|null
     */
    public function leftUndone(): ?array
    {
        if (!$this->connection->getSchemaBuilder()->hasTable('larena_install_state')) {
            return null;
        }
        $payload = json_decode((string) $this->connection->table('larena_install_state')->where('state_key', self::STATE_KEY)->value('payload'), true);
        $left = is_array($payload) ? ($payload[self::UNFINISHED] ?? null) : null;

        return is_array($left) ? array_values(array_filter($left, is_string(...))) : null;
    }

    public function bootstrap(FirstRunPayload $payload): FirstRunContext
    {
        $errors = [];
        foreach ($this->contributors as $contributor) {
            foreach ($contributor->validate($payload) as $field => $message) {
                $errors[$field] ??= $message;
            }
        }
        if ($errors !== []) {
            throw new FirstRunValidationFailed($errors);
        }

        $context = $this->connection->transaction(function () use ($payload): FirstRunContext {
            if (!$this->availability()->isAvailable()) {
                throw new \DomainException('first_run_closed');
            }

            $attempt = bin2hex(random_bytes(16));
            $now = new \DateTimeImmutable();
            $this->connection->table('larena_install_state')->insert([
                'state_key' => self::STATE_KEY,
                'state_status' => 'initializing',
                'launch_record_id' => $attempt,
                'evidence_path' => null,
                'payload' => json_encode(['contributors' => $this->steps], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $context = new FirstRunContext();
            foreach ($this->contributors as $contributor) {
                $context = $contributor->apply($payload, $context);
            }

            $updated = $this->connection->table('larena_install_state')
                ->where('state_key', self::STATE_KEY)
                ->where('state_status', 'initializing')
                ->where('launch_record_id', $attempt)
                ->update(['state_status' => 'completed', 'updated_at' => new \DateTimeImmutable()]);
            if ($updated !== 1) {
                throw new \RuntimeException('first_run_marker_completion_failed');
            }

            return $context;
        }, 3);

        return $context->withUnfinished($this->followUps());
    }

    /**
     * What the steps left undone after the commit, kept in the marker too, so the installation's check tells a section
     * that this first run owed from one an older version never made. An empty list says everything was done.
     *
     * @return array<string, string>
     */
    private function followUps(): array
    {
        $unfinished = [];
        $asked = false;
        foreach ($this->contributors as $contributor) {
            if ($contributor instanceof FirstRunFollowUps) {
                $asked = true;
                $unfinished += $contributor->unfinished();
            }
        }
        if ($asked) {
            $this->connection->table('larena_install_state')->where('state_key', self::STATE_KEY)->update([
                'payload' => json_encode(['contributors' => $this->steps, self::UNFINISHED => array_keys($unfinished)], JSON_THROW_ON_ERROR),
                'updated_at' => new \DateTimeImmutable(),
            ]);
        }

        return $unfinished;
    }
}
