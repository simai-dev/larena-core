<?php

declare(strict_types=1);

/**
 * The package's own `src/` answers for `Larena\Core\…`, whichever Composer tree supplies the rest.
 *
 * The tests borrow an autoloader from the workspace or the entry application when the package has no vendor tree of
 * its own. Such a tree carries a `larena/core` of its own — a link to some other checkout — and without this loader the
 * tests ran against that copy instead of the one being changed, so the hook came out green without testing the change.
 * Called after every borrowed autoloader is required: Composer puts each new loader first, so this one is put back first.
 */
function larena_core_prefer_own_sources(): void
{
    static $loader = null;
    if ($loader !== null) {
        spl_autoload_unregister($loader);
    }
    $src = dirname(__DIR__, 2).'/src/';
    $loader = static function (string $class) use ($src): void {
        if (!str_starts_with($class, 'Larena\\Core\\')) {
            return;
        }
        $file = $src.str_replace('\\', '/', substr($class, strlen('Larena\\Core\\'))).'.php';
        if (is_file($file)) {
            require $file;
        }
    };
    spl_autoload_register($loader, true, true);
}

/**
 * Stops the run when a `Larena\Core` class came from outside this package's `src/` — a class some borrowed tree loaded
 * before the package's loader was first — rather than letting the tests pass on another checkout's code.
 */
function larena_core_assert_own_sources(string ...$classes): void
{
    $src = realpath(dirname(__DIR__, 2).'/src');
    foreach ($classes as $class) {
        if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
            continue;
        }
        $file = (new ReflectionClass($class))->getFileName();
        $real = is_string($file) ? realpath($file) : false;
        if ($src === false || $real === false || !str_starts_with($real, $src.DIRECTORY_SEPARATOR)) {
            fwrite(STDERR, sprintf(
                "%s was loaded from %s, not from this package (%s): the tests would check another copy of larena/core.\n"
                ."Run the tests from a checkout whose own sources come first, or point LARENA_ENTRY_APP_ROOT at an application whose larena/core is this checkout.\n",
                $class,
                is_string($file) ? $file : 'an unknown file',
                $src === false ? dirname(__DIR__, 2).'/src' : $src,
            ));
            exit(1);
        }
    }
}
