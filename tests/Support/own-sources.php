<?php

declare(strict_types=1);

/**
 * The package's own `src/` answers for `Larena\Storage\…`, whichever Composer tree supplies the rest.
 *
 * A borrowed workspace or entry-application tree carries a `larena/storage` of its own — a link to some other
 * checkout — and the tests ran against that copy instead of the one being changed, so the hook came out green without
 * testing the change. Called after a borrowed autoloader is required: Composer puts each new loader first.
 */
function larena_storage_prefer_own_sources(): void
{
    static $loader = null;
    if ($loader !== null) {
        spl_autoload_unregister($loader);
    }
    $src = dirname(__DIR__, 2).'/src/';
    $loader = static function (string $class) use ($src): void {
        if (!str_starts_with($class, 'Larena\\Storage\\')) {
            return;
        }
        $file = $src.str_replace('\\', '/', substr($class, strlen('Larena\\Storage\\'))).'.php';
        if (is_file($file)) {
            require $file;
        }
    };
    spl_autoload_register($loader, true, true);
}

/**
 * Stops the run when a `Larena\Storage` class comes from outside this package's `src/`, with the reason, rather than
 * letting the tests pass on another checkout's code.
 */
function larena_storage_assert_own_sources(string ...$classes): void
{
    $src = realpath(dirname(__DIR__, 2).'/src');
    foreach ($classes as $class) {
        $file = class_exists($class) || interface_exists($class) ? (new ReflectionClass($class))->getFileName() : false;
        $real = is_string($file) ? realpath($file) : false;
        if ($src !== false && $real !== false && str_starts_with($real, $src.DIRECTORY_SEPARATOR)) {
            continue;
        }
        fwrite(STDERR, sprintf(
            "%s comes from %s, not from this package (%s): the tests would check another copy of larena/storage.\n"
            ."Give the package a vendor tree whose larena/storage is this checkout (composer install, or the workspace link), "
            ."or point LARENA_ENTRY_APP_ROOT at an application whose larena/storage is this checkout.\n",
            $class,
            is_string($file) ? $file : 'nowhere (the class is not found)',
            $src === false ? dirname(__DIR__, 2).'/src' : $src,
        ));
        exit(1);
    }
}
