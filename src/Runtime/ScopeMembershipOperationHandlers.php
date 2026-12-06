<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use InvalidArgumentException;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationHandler;
use Larena\Core\Contracts\OperationProposalHandler;
use Larena\Core\Contracts\ScopeLegacyAliases;
use Larena\Core\Contracts\ScopeMembershipRegistry;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Contracts\ScopeResourceBindings;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\Exceptions\OperationProposalUnsupported;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Scope\ScopeAuditEventCatalog;
use Larena\Core\Scope\ScopeRef;

/**
 * The scope model's memberships, default scope, resource bindings and older references as operations (code-to-TZ
 * slice 2026-12-06: the methods were in code under other names). Each operation calls one existing method of
 * ScopeMembershipRegistry, ScopeResourceBindings or ScopeLegacyAliases and adds no rule of its own; changes need
 * core.scope.manage like the other scope changes, reads core.scope.read.
 *
 * A resource is bound once and there is no unbinding, so binding is not reversible and runs only against an approved
 * proposal.
 */
final readonly class ScopeMembershipOperationHandlers implements OperationHandler, OperationProposalHandler
{
    public const ASSIGN = 'core.scope.membership.assign';
    public const REVOKE = 'core.scope.membership.revoke';
    public const LIST = 'core.scope.membership.list';
    public const DEFAULT_READ = 'core.scope.default.read';
    public const DEFAULT_SET = 'core.scope.default.set';
    public const BIND = 'core.scope.resource.bind';
    public const LOCATE = 'core.scope.resource.locate';
    public const LEGACY = 'core.scope.legacy_alias.resolve';

    public function __construct(
        private ScopeMembershipRegistry $memberships,
        private ScopeResourceBindings $resources,
        private ScopeLegacyAliases $aliases,
    ) {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        $change = static fn (string $name, string $event, string $key, bool $reversible = true): OperationDescriptor => new OperationDescriptor(
            name: $name,
            executionMode: OperationExecutionMode::Sync,
            accessScope: 'core.scope.manage',
            auditEvent: $event,
            idempotencyKey: $key,
            transactional: true,
            riskClass: OperationRiskClass::Change,
            reversible: $reversible,
        );
        $read = static fn (string $name): OperationDescriptor => new OperationDescriptor(
            name: $name,
            executionMode: OperationExecutionMode::Sync,
            accessScope: 'core.scope.read',
            riskClass: OperationRiskClass::Read,
            reversible: true,
        );

        $indexed = [];
        foreach ([
            $change(self::ASSIGN, ScopeAuditEventCatalog::MEMBERSHIP_ASSIGNED, 'subject_ref'),
            $change(self::REVOKE, ScopeAuditEventCatalog::MEMBERSHIP_REVOKED, 'subject_ref'),
            $read(self::LIST),
            $read(self::DEFAULT_READ),
            $change(self::DEFAULT_SET, ScopeAuditEventCatalog::DEFAULT_CHANGED, 'subject_ref'),
            $change(self::BIND, ScopeAuditEventCatalog::RESOURCE_BOUND, 'resource_ref', false),
            $read(self::LOCATE),
            $read(self::LEGACY),
        ] as $descriptor) {
            $indexed[$descriptor->name] = $descriptor;
        }

        return $indexed;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        try {
            return match ($descriptor->name) {
                self::ASSIGN => $this->assign($context),
                self::REVOKE => $this->revoke($context),
                self::LIST => $this->list($context),
                self::DEFAULT_READ => ['scope' => self::record($this->memberships->defaultScopeOf($this->string($context, 'subject_ref')))],
                self::DEFAULT_SET => $this->setDefault($context),
                self::BIND => $this->bind($context),
                self::LOCATE => $this->locate($context),
                self::LEGACY => $this->legacy($context),
                default => throw new ScopeBoundaryViolation('unknown_operation', sprintf('Operation "%s" is not a scope membership operation.', $descriptor->name)),
            };
        } catch (InvalidArgumentException $invalid) {
            // The registries refuse a malformed subject, resource or cursor with a code of their own.
            throw new ScopeBoundaryViolation('invalid_input', $invalid->getMessage());
        }
    }

    /**
     * What a change would do, read without making it.
     *
     * @return array<string, mixed>
     */
    public function propose(OperationDescriptor $descriptor, OperationContext $context): array
    {
        return match ($descriptor->name) {
            self::ASSIGN, self::REVOKE => [
                'kind' => $descriptor->name === self::ASSIGN ? 'assign_scope_membership' : 'revoke_scope_membership',
                'scope_ref' => $this->scope($context)->toString(),
                'subject_ref' => $this->string($context, 'subject_ref'),
            ],
            self::DEFAULT_SET => [
                'kind' => 'set_default_scope',
                'scope_ref' => $this->scope($context)->toString(),
                'subject_ref' => $this->string($context, 'subject_ref'),
            ],
            self::BIND => [
                'kind' => 'bind_scope_resource',
                'scope_ref' => $this->scope($context)->toString(),
                'resource_type' => $this->string($context, 'resource_type'),
                'resource_ref' => $this->string($context, 'resource_ref'),
            ],
            default => throw new OperationProposalUnsupported($descriptor->name),
        };
    }

    /** @return array<string, mixed> */
    private function assign(OperationContext $context): array
    {
        $scope = $this->scope($context);
        $subject = $this->string($context, 'subject_ref');
        $this->memberships->assign($scope, $subject, $context->actorId, $context->correlationId);

        return $this->membership($scope, $subject);
    }

    /** @return array<string, mixed> */
    private function revoke(OperationContext $context): array
    {
        $scope = $this->scope($context);
        $subject = $this->string($context, 'subject_ref');
        $this->memberships->revoke($scope, $subject, $context->actorId, $context->correlationId);

        return $this->membership($scope, $subject);
    }

    /** @return array<string, mixed> */
    private function membership(ScopeRef $scope, string $subject): array
    {
        return [
            'scope_ref' => $scope->toString(),
            'subject_ref' => $subject,
            'member' => $this->memberships->isMember($scope, $subject),
            'default_scope' => self::record($this->memberships->defaultScopeOf($subject)),
        ];
    }

    /** @return array<string, mixed> */
    private function list(OperationContext $context): array
    {
        $subject = $this->string($context, 'subject_ref');
        $page = $this->memberships->scopesOf(
            $subject,
            $this->optionalString($context, 'search'),
            $this->optionalString($context, 'cursor'),
            $this->limit($context),
        );

        return [
            'scopes' => array_map(static fn (ScopeRecord $record): array => $record->toArray(), $page['items']),
            'next_cursor' => $page['next_cursor'],
            'total' => $this->memberships->countScopesOf($subject),
        ];
    }

    /** @return array<string, mixed> */
    private function setDefault(OperationContext $context): array
    {
        $subject = $this->string($context, 'subject_ref');
        $this->memberships->setDefault($subject, $this->scope($context));

        return ['subject_ref' => $subject, 'scope' => self::record($this->memberships->defaultScopeOf($subject))];
    }

    /** @return array<string, mixed> */
    private function bind(OperationContext $context): array
    {
        $type = $this->string($context, 'resource_type');
        $ref = $this->string($context, 'resource_ref');
        $this->resources->bind($type, $ref, $this->scope($context));

        return ['resource_type' => $type, 'resource_ref' => $ref, 'scope' => self::record($this->resources->scopeOf($type, $ref))];
    }

    /**
     * Where a resource is bound (resource_ref given; with scope_ref, whether it belongs there), or the resources of
     * one type bound to a scope, a page at a time (scope_ref without resource_ref).
     *
     * @return array<string, mixed>
     */
    private function locate(OperationContext $context): array
    {
        $type = $this->string($context, 'resource_type');
        $ref = $this->optionalString($context, 'resource_ref');
        $scopeRef = $this->optionalString($context, 'scope_ref');
        if ($ref === null && $scopeRef === null) {
            throw new ScopeBoundaryViolation('invalid_input', 'core.scope.resource.locate requires "resource_ref" or "scope_ref".');
        }
        if ($ref === null) {
            $page = $this->resources->listRefs(ScopeRef::parse((string) $scopeRef), $type, $this->optionalString($context, 'cursor'), $this->limit($context));

            return ['resource_type' => $type, 'scope_ref' => $scopeRef, 'resource_refs' => $page['items'], 'next_cursor' => $page['next_cursor']];
        }
        $located = ['resource_type' => $type, 'resource_ref' => $ref, 'scope' => self::record($this->resources->scopeOf($type, $ref))];
        if ($scopeRef !== null) {
            $located['belongs'] = $this->resources->belongsTo($type, $ref, ScopeRef::parse($scopeRef));
        }

        return $located;
    }

    /** @return array<string, mixed> */
    private function legacy(OperationContext $context): array
    {
        $record = $this->aliases->resolveLegacy($this->string($context, 'legacy_ref'));

        return ['resolved' => $record !== null, 'scope' => self::record($record)];
    }

    /** @return array<string, mixed>|null */
    private static function record(?ScopeRecord $record): ?array
    {
        return $record?->toArray();
    }

    private function scope(OperationContext $context): ScopeRef
    {
        return ScopeRef::parse($this->string($context, 'scope_ref'));
    }

    private function limit(OperationContext $context): int
    {
        $limit = $context->metadata['limit'] ?? 50;
        if (!is_int($limit) || $limit < 1 || $limit > 200) {
            throw new ScopeBoundaryViolation('invalid_input', '"limit" must be an integer from 1 to 200.');
        }

        return $limit;
    }

    private function string(OperationContext $context, string $key): string
    {
        $value = $context->metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new ScopeBoundaryViolation('invalid_input', sprintf('Scope operation requires a non-empty "%s".', $key));
        }

        return $value;
    }

    private function optionalString(OperationContext $context, string $key): ?string
    {
        $value = $context->metadata[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
