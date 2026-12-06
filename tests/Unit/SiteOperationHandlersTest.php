<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../support/operation-registry-fixtures.php';

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationResult;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Core\Features\FeatureSet;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Core\Runtime\CatalogOperationHandler;
use Larena\Core\Runtime\FeatureSetOperationHandlers;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Runtime\RegistryOperationRuntime;
use Larena\Core\Runtime\SiteOperationHandlers;
use Larena\Core\Runtime\SyncOperationRuntime;
use Larena\Core\Runtime\UndeclaredCapabilityGate;
use Larena\Core\Scenario\SiteScenarioCatalog;
use Larena\Core\Site\ConfiguredSiteLanguages;

/**
 * A site's languages, the site scenarios and the product's feature set read as operations (code-to-TZ slice
 * 2026-12-06), through the operation registry.
 */
$registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider()]);
$scenarios = SiteScenarioCatalog::fromDirectories(['larena/core' => dirname(__DIR__, 2) . '/resources/scenarios']);

$compose = static function (SiteLanguages $languages, FeatureSet $features, bool $allow = true) use ($registry, $scenarios): RegistryOperationRuntime {
    $catalog = new OperationHandlerCatalog();
    $catalog->register('core.handler.site', static fn (): SiteOperationHandlers => new SiteOperationHandlers($languages, $scenarios, static fn (): string => 'site:main'));
    $catalog->register('core.handler.feature_set', static fn (): FeatureSetOperationHandlers => new FeatureSetOperationHandlers($features));
    $handler = new CatalogOperationHandler($registry, $catalog);

    return new RegistryOperationRuntime($registry, new SyncOperationRuntime(new LarenaTestAllowGate($allow), new UndeclaredCapabilityGate(), new LarenaTestAuditRecorder(), $handler), $handler);
};
$run = static fn (RegistryOperationRuntime $runtime, string $name, array $input = []): OperationResult => $runtime->execute($name, new OperationContext('actor:admin', 'corr-site', metadata: $input));
$ok = static function (OperationResult $result, string $what): array {
    assert($result->successful(), $what . ': ' . json_encode($result->runtimeTrace));

    return $result->payload ?? [];
};

// Declared, read-only, carried by their handlers.
$refs = CoreOperationProvider::handlerRefs();
assert($refs['core.site_languages.explain'] === 'core.handler.site' && $refs['core.site_scenario.list'] === 'core.handler.site');
assert($refs['core.product_feature_set.resolve'] === 'core.handler.feature_set' && $refs['core.product_feature_set.validate'] === 'core.handler.feature_set');
foreach (['core.site_languages.explain', 'core.site_scenario.list', 'core.product_feature_set.resolve', 'core.product_feature_set.validate'] as $name) {
    assert($registry->describe($name)->isRead(), $name . ' only reads');
}

$features = new FeatureSet();
$features->declare('larena/admin', ['admin.roles_editor' => ['requires' => [], 'operations' => ['access.role.update']]]);
$runtime = $compose(new ConfiguredSiteLanguages(['en', 'de'], 'ru'), $features);

// The configuration's languages: the main one at the root, the others in their folders, the common structure.
$explained = $ok($run($runtime, 'core.site_languages.explain'), 'languages');
assert($explained['site_ref'] === 'site:main' && $explained['source'] === 'configuration' && $explained['main'] === 'ru');
assert($explained['main_in_folder'] === false && $explained['structure'] === 'common');
assert($explained['languages'] === [
    ['code' => 'ru', 'main' => true, 'folder' => ''],
    ['code' => 'en', 'main' => false, 'folder' => '/en'],
    ['code' => 'de', 'main' => false, 'folder' => '/de'],
], json_encode($explained['languages']));
assert(!$run($runtime, 'core.site_languages.explain', ['site_ref' => 'organization:acme'])->successful(), 'only a site has languages');
assert(!$run($compose(new ConfiguredSiteLanguages([], 'en'), $features, false), 'core.site_languages.explain')->successful(), 'no right, no answer');

// A site's own settings: the main language in its folder too, an own structure.
$settings = new class implements SiteLanguages {
    public function languages(string $siteRef): array
    {
        return $siteRef === 'site:shop' ? ['en', 'fr'] : ['en'];
    }

    public function main(string $siteRef): string
    {
        return 'en';
    }

    public function mainInFolder(string $siteRef): bool
    {
        return $siteRef === 'site:shop';
    }

    public function ownStructure(string $siteRef): bool
    {
        return $siteRef === 'site:shop';
    }
};
$shop = $ok($run($compose($settings, $features), 'core.site_languages.explain', ['site_ref' => 'site:shop']), 'shop languages');
assert($shop['source'] === 'site_settings' && $shop['main_in_folder'] === true && $shop['structure'] === 'own');
assert(array_column($shop['languages'], 'folder') === ['/en', '/fr']);

// The scenarios a site can start from, with what they switch on and the keys they write.
$listed = $ok($run($runtime, 'core.site_scenario.list'), 'scenarios')['scenarios'];
assert(array_column($listed, 'scenario_id') === array_map(static fn ($scenario): string => $scenario->id, $scenarios->all()));
assert(in_array('blog', array_column($listed, 'scenario_id'), true));
foreach ($listed as $scenario) {
    assert(array_is_list($scenario['settings']) && is_bool($scenario['sitepack']), 'setting keys, never values');
}

// The feature set: every feature on without a product choice; an exact list otherwise.
$all = $ok($run($runtime, 'core.product_feature_set.resolve', ['feature' => 'admin.roles_editor']), 'resolve');
assert($all['chosen'] === false && $all['enabled'] === ['admin.roles_editor'] && $all['on'] === true);
assert($all['features'][0] === ['name' => 'admin.roles_editor', 'package' => 'larena/admin', 'on' => true, 'requires' => []]);
assert($ok($run($runtime, 'core.product_feature_set.validate'), 'validate')['valid'] === true);

$chosen = new FeatureSet(['site.pages']);
$chosen->declare('larena/admin', ['admin.roles_editor' => ['requires' => []]]);
$off = $ok($run($compose(new ConfiguredSiteLanguages([], 'en'), $chosen), 'core.product_feature_set.resolve', ['feature' => 'admin.roles_editor']), 'resolve chosen');
assert($off['chosen'] === true && $off['enabled'] === [] && $off['on'] === false);
$invalid = $ok($run($compose(new ConfiguredSiteLanguages([], 'en'), $chosen), 'core.product_feature_set.validate'), 'validate chosen');
assert($invalid['valid'] === false && $invalid['problem'] === 'larena_feature_unknown: site.pages', json_encode($invalid));

echo "SiteOperationHandlersTest: ok\n";
