<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/operation-registry-fixtures.php';

use Larena\Core\Exceptions\OperationDeclarationInvalid;
use Larena\Core\Registry\OperationDeclarationLoader;

$loader = new OperationDeclarationLoader();

/**
 * @param array<string, mixed> $document
 */
function larena_reject(OperationDeclarationLoader $loader, array $document, string $expectedReason): void
{
    try {
        $loader->fromArray($document, 'fixture.yaml', 'larena/core');
    } catch (OperationDeclarationInvalid $rejection) {
        assert(
            $rejection->reasonCode === $expectedReason,
            'expected ' . $expectedReason . ', got ' . $rejection->reasonCode,
        );

        return;
    }

    throw new RuntimeException('the loader must reject: expected ' . $expectedReason);
}

$valid = [
    'schema' => 'larena.operations.contract.v1',
    'package' => 'larena/core',
    'version' => '1.0.0',
    'operations' => [[
        'name' => 'core.thing.change',
        'execution_mode' => 'sync',
        'risk' => 'change',
        'reversible' => true,
        'audit_event' => 'core.thing.changed',
        'input' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
        'output' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
        'receipt' => ['type' => 'object', 'properties' => ['change' => ['type' => 'string']]],
    ]],
];

assert(count($loader->fromArray($valid, 'fixture.yaml', 'larena/core')) === 1);

// The Batch 2 defect, reproduced. Two operation entries were appended after the
// neighbouring key, so YAML read them as members of the wrong list. Here the
// wrong list is a top-level key the contract does not know at all.
$defect = $valid;
$defect['presets'] = ['administrator', ['code' => 'core.thing.read', 'risk' => 'high']];
larena_reject($loader, $defect, 'unknown_top_level_key');

// The same mistake one level down: a scalar where a mapping belongs.
$scalarMember = $valid;
$scalarMember['operations'] = ['core.thing.change'];
larena_reject($loader, $scalarMember, 'operation_not_a_mapping');

$unknownOperationKey = $valid;
$unknownOperationKey['operations'][0]['presets'] = ['administrator'];
larena_reject($loader, $unknownOperationKey, 'unknown_operation_key');

$duplicate = $valid;
$duplicate['operations'][] = $valid['operations'][0];
larena_reject($loader, $duplicate, 'duplicate_operation_name');

larena_reject($loader, ['schema' => 'other', 'package' => 'larena/core', 'operations' => []], 'unknown_schema');
larena_reject($loader, ['schema' => 'larena.operations.contract.v1', 'package' => 'other/core', 'operations' => []], 'invalid_package');

$wrongPackage = $valid;
$wrongPackage['package'] = 'larena/access';
larena_reject($loader, $wrongPackage, 'package_mismatch');

$emptyOperations = $valid;
$emptyOperations['operations'] = [];
larena_reject($loader, $emptyOperations, 'operations_not_a_list');

foreach ([
    ['execution_mode', 'denied', 'invalid_execution_mode'],
    ['risk', 'catastrophic', 'invalid_risk_class'],
    ['reversible', 'yes', 'invalid_reversible'],
    ['transactional', 'yes', 'invalid_transactional'],
    ['transports', ['carrier-pigeon'], 'unknown_transport'],
    ['input', [], 'invalid_schema'],
    ['access_scope', '', 'invalid_access_scope'],
] as [$field, $value, $reason]) {
    $broken = $valid;
    $broken['operations'][0][$field] = $value;
    larena_reject($loader, $broken, $reason);
}

foreach (['name', 'execution_mode', 'risk', 'reversible', 'input', 'output'] as $required) {
    $missing = $valid;
    unset($missing['operations'][0][$required]);
    larena_reject($loader, $missing, 'missing_operation_field');
}

$badName = $valid;
$badName['operations'][0]['name'] = 'Thing';
larena_reject($loader, $badName, 'invalid_declaration');

$unknownSchemaField = $valid;
$unknownSchemaField['operations'][0]['input']['exclusiveMinimum'] = 1;
larena_reject($loader, $unknownSchemaField, 'unknown_schema_field');

// minItems and maxItems (coordinator 2026-12-21): a whole number from 0, on an array schema only, minItems not above
// maxItems; the same rules as larena/rest's api.yaml loader.
$withList = static function (array $listRules) use ($valid): array {
    $document = $valid;
    $document['operations'][0]['input']['properties']['ids'] = ['type' => 'array', 'items' => ['type' => 'integer']] + $listRules;

    return $document;
};
foreach ([['maxItems' => 200], ['minItems' => 0], ['minItems' => 1, 'maxItems' => 200], ['minItems' => 3, 'maxItems' => 3]] as $acceptedRules) {
    $accepted = $loader->fromArray($withList($acceptedRules), 'fixture.yaml', 'larena/core')[0];
    assert($accepted->inputSchema['properties']['ids'] === ['type' => 'array', 'items' => ['type' => 'integer']] + $acceptedRules);
}
$nullableList = $valid;
$nullableList['operations'][0]['output']['properties']['ids'] = ['type' => ['array', 'null'], 'items' => ['type' => 'integer'], 'maxItems' => 5];
assert(count($loader->fromArray($nullableList, 'fixture.yaml', 'larena/core')) === 1);
foreach ([
    ['maxItems' => -1],
    ['minItems' => -1],
    ['maxItems' => '200'],
    ['maxItems' => 1.5],
    ['maxItems' => null],
    ['maxItems' => true],
    ['maxItems' => 1000001],
    ['minItems' => 5, 'maxItems' => 4],
] as $brokenRules) {
    larena_reject($loader, $withList($brokenRules), 'invalid_schema');
}
$notAList = $valid;
$notAList['operations'][0]['input']['properties']['id']['maxItems'] = 1;
larena_reject($loader, $notAList, 'invalid_schema');
$objectBound = $valid;
$objectBound['operations'][0]['receipt']['minItems'] = 1;
larena_reject($loader, $objectBound, 'invalid_schema');
$nestedBound = $withList([]);
$nestedBound['operations'][0]['input']['properties']['ids']['items']['maxItems'] = 2;
larena_reject($loader, $nestedBound, 'invalid_schema');

// A list document instead of a mapping. The helper's own signature says mapping,
// so this one case goes straight to the loader.
try {
    $loader->fromArray(['a', 'b'], 'fixture.yaml', 'larena/core');
    throw new RuntimeException('a list document must be rejected');
} catch (OperationDeclarationInvalid $rejection) {
    assert($rejection->reasonCode === 'not_a_mapping');
}

try {
    $loader->loadFile(__DIR__ . '/does-not-exist.yaml');
    throw new RuntimeException('a missing file must be rejected');
} catch (OperationDeclarationInvalid $rejection) {
    assert($rejection->reasonCode === 'unreadable_file');
}


// The channels of an operation (owner 2026-12-09, core.operation_transport): rest, mcp and queue are channels a
// package lists beside local; with none listed an operation is local only, closed outward.
$channels = $valid;
$channels['operations'][0]['transports'] = ['local', 'rest', 'mcp', 'queue'];
$declared = $loader->fromArray($channels, 'fixture.yaml', 'larena/core')[0];
assert(array_map(static fn (\Larena\Core\Enums\TransportKind $kind): string => $kind->value, $declared->transports) === ['local', 'rest', 'mcp', 'queue']);
assert($declared->allowsTransport(\Larena\Core\Enums\TransportKind::Rest) && \Larena\Core\Enums\TransportKind::Rest->isOutward() && \Larena\Core\Enums\TransportKind::Mcp->isOutward());
assert(! \Larena\Core\Enums\TransportKind::Queue->isOutward() && ! \Larena\Core\Enums\TransportKind::Local->isOutward() && ! \Larena\Core\Enums\TransportKind::Network->isOutward());
$closed = $loader->fromArray($valid, 'fixture.yaml', 'larena/core')[0];
assert(! $closed->allowsTransport(\Larena\Core\Enums\TransportKind::Rest), 'no transports listed: local only, closed outward');
larena_reject($loader, array_replace_recursive($valid, ['operations' => [['transports' => ['REST']]]]), 'unknown_transport');

echo "Operation declaration rejection passed.\n";
