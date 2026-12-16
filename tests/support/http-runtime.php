<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

require_once __DIR__ . '/own-sources.php';

/**
 * The Laravel classes a test needs beyond the package vendor tree: by default the HTTP request, response and cache
 * classes of the site middleware tests; a test that builds the application names illuminate/foundation's classes. The
 * package tree carries the parts of Laravel it requires (a fresh install has illuminate/http and illuminate/cache, but
 * never illuminate/foundation), so the entry application's tree fills only the gaps the test names; the package's own
 * loader stays first, so every class it has still comes from it.
 *
 * @param list<class-string> $classes
 */
function larena_core_require_http_runtime(array $classes = [\Illuminate\Http\Request::class, \Illuminate\Cache\Repository::class]): void
{
    if (larena_core_missing_classes($classes) === []) {
        return;
    }
    $packageRoot = dirname(__DIR__, 2);
    $entryAppRoot = getenv('LARENA_ENTRY_APP_ROOT');
    $candidates = [
        dirname($packageRoot, 2) . '/app/vendor/autoload.php',
        dirname($packageRoot, 3) . '/larena/vendor/autoload.php',
    ];
    if (is_string($entryAppRoot) && $entryAppRoot !== '') {
        array_unshift($candidates, rtrim($entryAppRoot, '/') . '/vendor/autoload.php');
    }
    $own = ClassLoader::getRegisteredLoaders()[$packageRoot . '/vendor'] ?? null;
    foreach ($candidates as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            if ($own !== null) {
                $own->unregister();
                $own->register(true);
            }
            larena_core_prefer_own_sources();
            if (larena_core_missing_classes($classes) === []) {
                return;
            }
        }
    }

    fwrite(STDERR, 'This test needs '.implode(', ', larena_core_missing_classes($classes)).": install the entry app or set LARENA_ENTRY_APP_ROOT.\n");
    exit(1);
}

/**
 * The classes no registered autoloader finds yet; the answer changes once another loader is registered.
 *
 * @phpstan-impure
 *
 * @param list<class-string> $classes
 * @return list<class-string>
 */
function larena_core_missing_classes(array $classes): array
{
    return array_values(array_filter($classes, static fn (string $class): bool => !class_exists($class)));
}
