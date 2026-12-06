<?php

declare(strict_types=1);

return [
    // What the product's first run sets up (owner decision 2026-10-29: each product declares its own). The defaults
    // are the Larena CMS: the first administrator, the settings and the starter site, under the site:main root
    // scope. A product without storage declares ['auth', 'setting'] and its own root scope.
    'first_run' => [
        'steps' => ['auth', 'setting', 'site'],
        'root_scope' => 'site:main',
        'root_scope_label' => 'Main site',
    ],
    // Where this installation runs: production, staging or development. A site's domains are kept per environment
    // and only this one's are served. Empty follows APP_ENV: production is production, local and testing are
    // development, anything else is staging.
    'environment' => env('LARENA_ENVIRONMENT'),
    // Finding a request's site by its domain (sites plan, stage 2).
    'sites' => [
        // On (the default, for the CMS and the panel): ResolveSite and ResolveSiteLanguage run as global HTTP
        // middleware on every request. An application assembled without sites turns it off here or with
        // LARENA_SITES_MIDDLEWARE=false and adds the two middleware itself where it wants them, or not at all.
        'middleware' => (bool) env('LARENA_SITES_MIDDLEWARE', true),
        // The cache store of the compiled domain map; empty is the default store.
        'cache_store' => env('LARENA_SITES_CACHE_STORE'),
        // The scheme of redirect targets (http or https); empty follows the request.
        'scheme' => env('LARENA_SITES_SCHEME'),
        // Paths a redirect domain still serves itself, so the admin stays reachable on every domain.
        'redirect_except' => ['admin'],
        // A site's languages when no site setting answers for them (Contracts\SiteLanguages).
        'languages' => [],
    ],
    // Site scenarios (owner decision 2026-11-25): core ships «Сайт компании», «Интернет-магазин», «Блог», «Лендинг» and
    // «Портал для сотрудников» in resources/scenarios. A package offers its own as a folder of scenario documents:
    // package name => folder.
    'scenarios' => [
        'paths' => [],
    ],
    'web_install' => [
        'test_faults_enabled' => env('LARENA_CORE_WEB_INSTALL_TEST_FAULTS_ENABLED', false),
        'test_fault_checkpoint' => env('LARENA_CORE_WEB_INSTALL_TEST_FAULT_CHECKPOINT'),
    ],
    'operation_runtime' => [
        'default_execution_mode' => 'sync',
        'fail_closed_status' => 'invalid',
        'supported_execution_modes' => [
            'sync',
            'queued',
            'scheduled',
            'denied',
        ],
        'supported_decision_statuses' => [
            'allowed',
            'denied',
            'capability_locked',
            'invalid',
        ],
        'production_executor_enabled' => false,
    ],
    // SitePack archives are streamed; these bound hostile or broken archives only.
    'sitepack' => [
        'max_total_bytes' => env('LARENA_SITEPACK_MAX_TOTAL_BYTES', 2_147_483_648),
        'max_entries' => env('LARENA_SITEPACK_MAX_ENTRIES', 200_000),
        'max_line_bytes' => env('LARENA_SITEPACK_MAX_LINE_BYTES', 1_048_576),
        'max_json_depth' => env('LARENA_SITEPACK_MAX_JSON_DEPTH', 64),
        'max_expansion_ratio' => env('LARENA_SITEPACK_MAX_EXPANSION_RATIO', 200),
        'max_document_bytes' => env('LARENA_SITEPACK_MAX_DOCUMENT_BYTES', 67_108_864),
        // The folder core.sitepack.verify_integrity reads archives from; empty = the storage export folder.
        'directory' => env('LARENA_SITEPACK_DIRECTORY'),
    ],
];
