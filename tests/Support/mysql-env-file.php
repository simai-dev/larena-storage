<?php

declare(strict_types=1);

/**
 * The credentials file of the opt-in MySQL tests: the one LARENA_STORAGE_MYSQL_TEST_ENV_FILE names, or, when it is not
 * set, .env.auth-mfa-mysql-test of the `larena` directory beside the workspace. Every MySQL test asks here.
 *
 * A clean copy has no such file beside it, so whoever checks one names the file instead of copying it. Once the
 * variable is set there is no way back to the default: a file that cannot be used stops the test. The path is absolute,
 * so the test, composer and the root's script mean the same file whatever directory they run in. Messages name the
 * path, never what is in the file. The caller still checks what it always did: that git ignores the file, its owner-only
 * permissions and a local host.
 */
function larena_storage_mysql_env_file(): string
{
    $variable = 'LARENA_STORAGE_MYSQL_TEST_ENV_FILE';
    $name = '.env.auth-mfa-mysql-test';
    $path = getenv($variable);
    if ($path === false) {
        return dirname(__DIR__, 5) . '/larena/' . $name;
    }

    $refuse = static fn (string $code, string $why): never => throw new RuntimeException(
        sprintf('%s: %s is "%s", %s', $code, $variable, $path, $why),
    );
    if (!str_starts_with($path, '/')) {
        $refuse('storage_mysql_env_file_not_absolute', 'and an absolute path is required');
    }
    if (!is_file($path)) {
        $refuse('storage_mysql_env_file_missing', 'and there is no such file');
    }
    if (!is_readable($path)) {
        $refuse('storage_mysql_env_file_unreadable', 'and the file cannot be read');
    }
    $real = realpath($path);
    if ($real === false || basename($real) !== $name) {
        $refuse('storage_mysql_env_file_name_invalid', 'and the file must be named ' . $name);
    }
    $permissions = fileperms($real);
    if ($permissions === false || ($permissions & 0o077) !== 0) {
        $refuse('storage_mysql_env_permissions_unsafe', 'and only its owner may have access to the file (chmod 600)');
    }

    return $real;
}
