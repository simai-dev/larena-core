<?php

declare(strict_types=1);

require_once __DIR__ . '/../support/operation-registry-fixtures.php';

use Larena\Core\Contracts\OperationApproval;
use Larena\Core\Contracts\OperationAuditRecorder;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDecision;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Enums\OperationDecisionStatus;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Runtime\RegistryOperationRuntime;
use Larena\Core\Runtime\SyncOperationRuntime;

/** Keeps the audit context each recorded event was given. */
final class ConfirmationReasonAuditRecorder implements OperationAuditRecorder
{
    /** @var list<array<string, mixed>> */
    public array $auditContexts = [];

    public function recordDecision(OperationDescriptor $descriptor, OperationContext $context, OperationDecision $decision, string $phase): array
    {
        $this->auditContexts[] = $context->auditContext;

        return ['phase' => $phase];
    }

    public function recordResult(OperationDescriptor $descriptor, OperationContext $context, OperationResult $result, string $phase): array
    {
        $this->auditContexts[] = $context->auditContext;

        return ['phase' => $phase];
    }
}

$declaration = larena_test_declaration([
    'name' => 'test.thing.delete',
    'riskClass' => OperationRiskClass::Irreversible,
    'reversible' => false,
    'auditEvent' => 'test.thing.deleted',
]);
$registry = new DeclaredOperationRegistry();
$registry->register($declaration, larena_test_descriptor_for($declaration), 'core.handler.test');

$run = static function (?string $reason) use ($registry): array {
    $handler = new LarenaTestProposalHandler();
    $audit = new ConfirmationReasonAuditRecorder();
    $gate = new LarenaTestAllowGate(true);
    $runtime = new RegistryOperationRuntime($registry, new SyncOperationRuntime($gate, $gate, $audit, $handler), $handler);
    $context = larena_test_context('thing-7');
    $digest = $runtime->propose('test.thing.delete', $context)->payload['receipt']['proposal_digest'];
    $result = $runtime->execute('test.thing.delete', $context, new OperationApproval('test.thing.delete', $digest, 'approver-1', $reason));

    return [$result, $handler, $audit];
};

// A reason reaches every audit event of the executed operation, trimmed.
[$result, $handler, $audit] = $run("  Клиент попросил удалить\r\nвторая строка  ");
assert($result->decision->status === OperationDecisionStatus::Allowed);
assert($handler->writeCount() === 1);
assert($audit->auditContexts !== []);
foreach ($audit->auditContexts as $auditContext) {
    assert($auditContext === ['reason' => "Клиент попросил удалить\nвторая строка"], 'the reason must reach the audit event');
}

// Exactly REASON_MAX characters is accepted.
[$result, $handler, $audit] = $run(str_repeat('я', OperationApproval::REASON_MAX));
assert($result->decision->status === OperationDecisionStatus::Allowed);
assert($audit->auditContexts[0]['reason'] === str_repeat('я', OperationApproval::REASON_MAX));

// Without a reason, or with an empty one, everything is as before: no reason key.
foreach ([null, '', "  \n "] as $none) {
    [$result, $handler, $audit] = $run($none);
    assert($result->decision->status === OperationDecisionStatus::Allowed);
    assert($handler->writeCount() === 1);
    foreach ($audit->auditContexts as $auditContext) {
        assert($auditContext === [], 'no reason must leave the audit context as it was');
    }
}

// A reason too long, not UTF-8, or with a control character is refused before anything runs.
foreach ([str_repeat('я', OperationApproval::REASON_MAX + 1), "bad\x07bell", "tab\there", "\xff\xfe"] as $invalid) {
    [$result, $handler, $audit] = $run($invalid);
    assert($result->decision->status !== OperationDecisionStatus::Allowed);
    assert($result->decision->reasonCode === 'approval_reason_invalid');
    assert($handler->writeCount() === 0, 'an invalid reason must not execute anything');
    assert($audit->auditContexts === [], 'an invalid reason must reach no audit event');
}

// The reason is not part of the approved change: the digest check is unchanged.
$approval = new OperationApproval('test.thing.delete', 'sha256:' . str_repeat('0', 64), 'approver-1', 'why');
$handler = new LarenaTestProposalHandler();
$runtime = new RegistryOperationRuntime($registry, larena_test_runtime($handler), $handler);
assert($runtime->execute('test.thing.delete', larena_test_context('thing-7'), $approval)->decision->reasonCode === 'approval_mismatch');

echo "Confirmation reason passed.\n";
