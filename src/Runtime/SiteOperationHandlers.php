<?php

declare(strict_types=1);

namespace Larena\Core\Runtime;

use Closure;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationHandler;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Exceptions\ScopeBoundaryViolation;
use Larena\Core\Scenario\SiteScenario;
use Larena\Core\Scenario\SiteScenarioCatalog;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Site\ConfiguredSiteLanguages;
use Larena\Core\Site\SiteLanguageFolders;

/**
 * Reading a site's setup as operations (code-to-TZ slice 2026-12-06):
 *
 * - `core.site_languages.explain` — a site's languages as SiteLanguages answers them: the main one, the list, where
 *   each language's addresses stand (SiteLanguageFolders) and whether a language keeps its own structure, and whether
 *   the configuration answered or the site's settings did. Languages are changed in the admin site settings only.
 * - `core.site_scenario.list` — the scenarios a site can start from (SiteScenarioCatalog), with the capabilities each
 *   switches on and the setting keys it writes, never their values. Applying a scenario is not an operation here.
 *
 * Both only read.
 */
final readonly class SiteOperationHandlers implements OperationHandler
{
    public const LANGUAGES = 'core.site_languages.explain';
    public const SCENARIOS = 'core.site_scenario.list';

    /** @param Closure(): string $defaultSite the site asked about when none is named */
    public function __construct(
        private SiteLanguages $languages,
        private SiteScenarioCatalog $scenarios,
        private Closure $defaultSite,
    ) {
    }

    /**
     * @return array<string, OperationDescriptor>
     */
    public static function descriptors(): array
    {
        return [
            self::LANGUAGES => new OperationDescriptor(
                name: self::LANGUAGES,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'core.scope.read',
                riskClass: OperationRiskClass::Read,
                reversible: true,
            ),
            self::SCENARIOS => new OperationDescriptor(
                name: self::SCENARIOS,
                executionMode: OperationExecutionMode::Sync,
                accessScope: 'core.solution.read',
                riskClass: OperationRiskClass::Read,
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
            self::LANGUAGES => $this->languages($context),
            self::SCENARIOS => ['scenarios' => array_map(static fn (SiteScenario $scenario): array => $scenario->toArray(), $this->scenarios->all())],
            default => throw new ScopeBoundaryViolation('unknown_operation', sprintf('Operation "%s" is not a site operation.', $descriptor->name)),
        };
    }

    /** @return array<string, mixed> */
    private function languages(OperationContext $context): array
    {
        $given = $context->metadata['site_ref'] ?? null;
        if ($given !== null && (!is_string($given) || trim($given) === '')) {
            throw new ScopeBoundaryViolation('invalid_input', '"site_ref" must be a site reference.');
        }
        $site = ScopeRef::parse(is_string($given) ? $given : ($this->defaultSite)());
        if ($site->kind !== ScopeKind::Site) {
            throw new ScopeBoundaryViolation('invalid_input', sprintf('"%s" is not a site.', $site->toString()));
        }
        $siteRef = $site->toString();
        $main = $this->languages->main($siteRef);
        $folders = new SiteLanguageFolders($this->languages);
        $languages = [];
        foreach ($this->languages->languages($siteRef) as $code) {
            $languages[] = ['code' => $code, 'main' => $code === $main, 'folder' => $folders->prefix($siteRef, $code)];
        }

        return [
            'site_ref' => $siteRef,
            'source' => $this->languages instanceof ConfiguredSiteLanguages ? 'configuration' : 'site_settings',
            'main' => $main,
            'main_in_folder' => $this->languages->mainInFolder($siteRef),
            'structure' => $this->languages->ownStructure($siteRef) ? 'own' : 'common',
            'languages' => $languages,
        ];
    }
}
