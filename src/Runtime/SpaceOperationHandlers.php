<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationHandler;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Scope\ScopeAuditEventCatalog;
use Larena\Core\Scope\ScopeRef;

/**
 * Spaces as operations (code-to-TZ slice 2026-12-06): a space is core's scope of kind space (stage «Э1»), so listing
 * spaces and setting who reads one are the registry's own methods, ScopeRegistry::list(ScopeKind::Space) and
 * ScopeRegistry::setSpaceReading(). Setting a space up with its members plane and roles is access's SpaceSetup and
 * stays there; archiving a space is core.scope.archive.
 */
final readonly class SpaceOperationHandlers implements OperationHandler
{
    public const LIST = 'core.scope.space.list';
    public const UPDATE = 'core.scope.space.update';

    public function __construct(private ScopeRegistry $scopes)
    {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        return [
            self::LIST => new OperationDescriptor(
                name: self::LIST,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'core.scope.read',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            self::UPDATE => new OperationDescriptor(
                name: self::UPDATE,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'core.scope.manage',
                auditEvent: ScopeAuditEventCatalog::SPACE_UPDATED,
                idempotencyKey: 'scope_ref',
                transactional: true,
                riskClass: OperationRiskClass::Change,
                reversible: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        return match ($descriptor->name) {
            self::LIST => ['spaces' => array_map(
                static fn (ScopeRecord $record): array => $record->toArray(),
                $this->scopes->list(ScopeKind::Space, (bool) ($context->metadata['include_archived'] ?? false)),
            )],
            self::UPDATE => $this->update($context),
            default => throw new ScopeBoundaryViolation('unknown_operation', sprintf('Operation "%s" is not a space operation.', $descriptor->name)),
        };
    }

    /**
     * Who reads the space's published pages and the solution that presents it; a profile not given stays as it is.
     *
     * @return array<string, mixed>
     */
    private function update(OperationContext $context): array
    {
        $ref = $context->metadata['scope_ref'] ?? null;
        $reading = $context->metadata['reading'] ?? null;
        if (!is_string($ref) || trim($ref) === '' || !is_string($reading)) {
            throw new ScopeBoundaryViolation('invalid_input', 'core.scope.space.update requires "scope_ref" and "reading".');
        }
        $space = ScopeRef::parse($ref);
        $value = SpaceReading::tryFrom($reading)
            ?? throw new ScopeBoundaryViolation('invalid_input', 'Space reading must be public, signed_in or members.');
        $profile = $context->metadata['profile'] ?? $this->scopes->read($space)?->profile;
        if ($profile !== null && !is_string($profile)) {
            throw new ScopeBoundaryViolation('invalid_input', '"profile" must be a string.');
        }

        return ['scope' => $this->scopes->setSpaceReading($space, $value, $profile)->toArray()];
    }
}
