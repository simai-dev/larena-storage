<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/mysql-disposable-database.php';

/*
 * Where the opt-in MySQL tests take their credentials: LARENA_STORAGE_MYSQL_TEST_ENV_FILE not set, set to a file that
 * is there, and set to one that is not. No server is asked, and the values are made up.
 */
$variable = 'LARENA_STORAGE_MYSQL_TEST_ENV_FILE';
$expect = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$refused = static function (string $path, string $code) use ($expect, $variable): void {
    putenv($variable . '=' . $path);
    try {
        larena_storage_mysql_credentials();
    } catch (RuntimeException $e) {
        $expect(str_starts_with($e->getMessage(), $code), $code . ' expected, got ' . $e->getMessage());
        $expect(!str_contains($e->getMessage(), 'made-up'), 'a message tells what is in the file');

        return;
    }
    throw new RuntimeException($code . ' expected, and the file was taken');
};
// A git hook names its own repository to every git below it.
foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_PREFIX'] as $git) {
    putenv($git);
}
$directory = realpath(sys_get_temp_dir()) . '/larena-storage-env-file-' . bin2hex(random_bytes(6));
$file = $directory . '/.env.auth-mfa-mysql-test';
mkdir($directory, 0o700);
try {
    // 1. Not set: the file beside the workspace, as before.
    putenv($variable);
    $expect(larena_storage_mysql_env_file() === dirname(__DIR__, 5) . '/larena/.env.auth-mfa-mysql-test', 'the default file');

    // 2. Set, and there: that file, with every check it always had.
    file_put_contents($file, "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_USERNAME=made-up-user\nDB_PASSWORD=made-up-password\n");
    chmod($file, 0o600);
    exec('git init --quiet ' . escapeshellarg($directory), $output, $status);
    $expect($status === 0, 'git init');
    $refused($file, 'storage_mysql_env_not_ignored');
    file_put_contents($directory . '/.gitignore', ".env.*\n");
    putenv($variable . '=' . $file);
    $expect(larena_storage_mysql_credentials() === ['host' => '127.0.0.1', 'port' => 3306, 'username' => 'made-up-user', 'password' => 'made-up-password'], 'the named file');
    chmod($file, 0o640);
    $refused($file, 'storage_mysql_env_permissions_unsafe');
    chmod($file, 0o600);

    // 3. Set, and not usable: a refusal, never the default file.
    $refused($directory . '/none/.env.auth-mfa-mysql-test', 'storage_mysql_env_file_missing');
    $refused($directory, 'storage_mysql_env_file_missing');
    $refused('.env.auth-mfa-mysql-test', 'storage_mysql_env_file_not_absolute');
    $refused('', 'storage_mysql_env_file_not_absolute');
    $refused($directory . '/.gitignore', 'storage_mysql_env_file_name_invalid');
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        chmod($file, 0);
        $refused($file, 'storage_mysql_env_file_unreadable');
        chmod($file, 0o600);
    }
    echo "StorageMySqlEnvFileTest passed.\n";
} finally {
    putenv($variable);
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
}
