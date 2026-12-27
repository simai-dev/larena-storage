<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationStarted;
use PDO;
use WeakMap;

/**
 * Whether a table of an optional step is migrated, asked of the database once per opened connection. Only a positive
 * answer is remembered: a table migrated later is seen at the next question. A migration in either direction may take
 * a table away: the answers are forgotten when one starts and none is kept until it ends, so after a failed one every
 * question goes to the database. A database restored in this process is read over a connection opened anew
 * (larena/backup reconnects), which has no answers yet.
 */
final class KnownTables
{
    /** @var WeakMap<PDO, array<string, true>>|null by the opened connection itself: reconnect() keeps Laravel's object */
    private static ?WeakMap $known = null;

    private static bool $migrating = false;

    /** @phpstan-impure */
    public static function has(Connection $connection, string $table): bool
    {
        self::$known ??= new WeakMap();
        if (isset(self::$known[$connection->getPdo()][$table])) {
            return true;
        }
        if (!$connection->getSchemaBuilder()->hasTable($table)) {
            return false;
        }
        if (!self::$migrating) {
            // Asked again: the question may have opened the connection anew.
            $pdo = $connection->getPdo();
            self::$known[$pdo] = (self::$known[$pdo] ?? []) + [$table => true];
        }

        return true;
    }

    public static function forget(bool $migrating = false): void
    {
        self::$known = null;
        self::$migrating = $migrating;
    }

    public static function watch(Dispatcher $events): void
    {
        $events->listen(MigrationStarted::class, static function (): void {
            self::forget(true);
        });
        $events->listen([MigrationEnded::class, MigrationsEnded::class], static function (): void {
            self::forget();
        });
    }
}
