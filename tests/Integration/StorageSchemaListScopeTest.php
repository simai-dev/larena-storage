<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/schema-list-scope-cases.php';

// The scope a page names to the list of a declared schema, on SQLite; StorageSchemaListScopeMySqlTest asks the same of MySQL.
// The settings keep views in a database that lasts, so it is a file.
$file = tempnam(sys_get_temp_dir(), 'larena-schema-list-');
assert(is_string($file));
register_shutdown_function(static fn (): bool => @unlink($file));
$container = new Container();
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
Facade::clearResolvedInstances();
Schema::swap($connection->getSchemaBuilder());

schemaListScopeCases($connection, new SqliteStorageViewDdl($connection));

echo "StorageSchemaListScopeTest passed.\n";
