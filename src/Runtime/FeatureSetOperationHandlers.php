<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use InvalidArgumentException;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationHandler;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Features\FeatureSet;

/**
 * The product's feature set as operations (code-to-TZ slice 2026-12-06): `core.product_feature_set.resolve` answers
 * which declared features are on (FeatureSet::on()/enabled()), `core.product_feature_set.validate` checks the product's
 * choice against what the packages declared (FeatureSet::validate()) and answers the first problem instead of
 * throwing it. Both only read; the choice is made in the product file at build.
 */
final readonly class FeatureSetOperationHandlers implements OperationHandler
{
    public const RESOLVE = 'core.product_feature_set.resolve';
    public const VALIDATE = 'core.product_feature_set.validate';

    public function __construct(private FeatureSet $features)
    {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        $indexed = [];
        foreach ([self::RESOLVE, self::VALIDATE] as $name) {
            $indexed[$name] = new OperationDescriptor(
                name: $name,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'core.solution.read',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            );
        }

        return $indexed;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(OperationDescriptor $descriptor, OperationContext $context): array
    {
        return match ($descriptor->name) {
            self::RESOLVE => $this->resolve($context),
            self::VALIDATE => $this->validate(),
            default => throw new ScopeBoundaryViolation('unknown_operation', sprintf('Operation "%s" is not a feature set operation.', $descriptor->name)),
        };
    }

    /** @return array<string, mixed> */
    private function resolve(OperationContext $context): array
    {
        $features = [];
        foreach ($this->features->declared() as $name => $feature) {
            $features[] = ['name' => $name, 'package' => $feature['package'], 'on' => $this->features->on($name), 'requires' => $feature['requires']];
        }
        $answer = ['chosen' => $this->features->chosen(), 'enabled' => $this->features->enabled(), 'features' => $features];
        $feature = $context->metadata['feature'] ?? null;
        if ($feature !== null) {
            if (!is_string($feature) || trim($feature) === '') {
                throw new ScopeBoundaryViolation('invalid_input', '"feature" must be a feature name.');
            }
            $answer['feature'] = $feature;
            $answer['on'] = $this->features->on($feature);
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    private function validate(): array
    {
        try {
            $this->features->validate();
        } catch (InvalidArgumentException $problem) {
            return ['valid' => false, 'problem' => $problem->getMessage()];
        }

        return ['valid' => true, 'problem' => null];
    }
}
