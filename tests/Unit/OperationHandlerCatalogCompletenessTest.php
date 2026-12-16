<?php

declare(strict_types=1);

require_once __DIR__.'/../bootstrap.php';
require_once __DIR__.'/../support/operation-registry-fixtures.php';
require_once __DIR__.'/../support/http-runtime.php';

// The package vendor tree carries no illuminate/foundation (a fresh install has illuminate/http, so asking for HTTP alone
// loaded nothing); the entry application's tree supplies the application and its config, as it does HTTP.
larena_core_require_http_runtime([\Illuminate\Foundation\Application::class, \Illuminate\Config\Repository::class]);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDecision;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Contracts\OperationRuntime;
use Larena\Core\Contracts\OperationRegistry;
use Larena\Core\Contracts\TopologyBinding;
use Larena\Core\Providers\Registrars\OperationRegistrar;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Runtime\StaticTopologyBinding;

/*
 * Every operation core declares has its handler in the application's catalog, so a declared operation also runs in the
 * built application, not only in a test that wires its handler by hand. The transport operations were declared with a
 * handler the application never registered (06.12.2026): they answered `handler not registered` through the registry.
 */
$app = new Application(sys_get_temp_dir());
$app->instance('config', new Repository([]));
OperationRegistrar::register($app);
// The runtime is access's to bind (with its access gate); a resolver that only explains and checks trust never calls it.
$app->instance(OperationRuntime::class, new class implements OperationRuntime {
    public function decide(OperationDescriptor $descriptor, OperationContext $context): OperationDecision
    {
        throw new LogicException('not called');
    }

    public function execute(OperationDescriptor $descriptor, OperationContext $context): OperationResult
    {
        throw new LogicException('not called');
    }

    public function explain(OperationDescriptor $descriptor, OperationContext $context): array
    {
        throw new LogicException('not called');
    }
});
if (!$app->bound(TopologyBinding::class)) {
    $app->instance(TopologyBinding::class, new StaticTopologyBinding());
}

$catalog = $app->make(OperationHandlerCatalog::class);
$missing = [];
foreach (CoreOperationProvider::handlerRefs() as $operation => $ref) {
    if (!$catalog->has($ref)) {
        $missing[] = $operation.' → '.$ref;
    }
}
assert($missing === [], 'operations without a handler in the application: '.implode(', ', $missing));

// A transport operation runs through the application's own handler: the local transport explains itself, and without a
// node trust verifier no node is trusted.
$registry = $app->make(OperationRegistry::class);
$transport = $catalog->resolve('core.handler.transport');
$explained = $transport->handle(
    $registry->descriptorFor('core.transport.explain'),
    new OperationContext('actor:admin', 'corr-transport', metadata: ['operation' => 'core.scope.list']),
);
assert(is_array($explained) && $explained !== [], 'the transport explains the route of an operation');
$trust = $transport->handle(
    $registry->descriptorFor('core.transport.verify_node_trust'),
    new OperationContext('actor:admin', 'corr-trust', metadata: ['node_id' => 'node-unknown']),
);
assert(($trust['trusted'] ?? null) === false, 'no verifier in the application means no trusted node');

echo "OperationHandlerCatalogCompletenessTest: ok\n";
