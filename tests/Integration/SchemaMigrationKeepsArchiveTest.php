<?php

declare(strict_types=1);

/*
 * A planned schema migration rewrites every record of the schema into a new version. A record is archived when its
 * current version was written by the operation `delete` (RecordWriteRules::ARCHIVING_OPERATION): the write guard, the
 * archive list, a record's `archived` flag and its restore all read that. The migration keeps what a record is: an
 * archived record stays archived (still only its restore writes it, and it restores), an active one stays active, and
 * the history before the migration is kept as it was.
 */

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Audit\Contracts\AuditEvent;
use Larena\Audit\Contracts\AuditEventDescriptor;
use Larena\Audit\Contracts\AuditSink;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\DatabaseStorageSchemaEvolution;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;

require_once __DIR__ . '/../../vendor/autoload.php';

function migrationArchiveExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array<string, mixed> */
function migrationArchiveDefinition(bool $withSubtitle): array
{
    $fields = [['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'public', 'constraints' => []]];
    if ($withSubtitle) {
        $fields[] = ['key' => 'subtitle', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'public', 'constraints' => []];
    }

    return ['schema_id' => 'docara.page.archived_move', 'owner_package' => 'larena/docara', 'fields' => $fields];
}

$path = tempnam(sys_get_temp_dir(), 'larena-storage-archive-migration-');
if (!is_string($path)) {
    throw new RuntimeException('archive_migration_tempfile_failed');
}

try {
    $container = new Container();
    $capsule = new Capsule($container);
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
    $capsule->setAsGlobal();
    $connection = $capsule->getConnection();
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.connection', $connection);
    $container->instance('db.schema', $connection->getSchemaBuilder());
    Facade::clearResolvedInstances();
    Schema::swap($connection->getSchemaBuilder());
    (require __DIR__ . '/../../database/migrations/2026_07_13_000001_create_larena_storage_version_tables.php')->up();
    (require __DIR__ . '/../../database/migrations/2026_07_14_000002_create_larena_storage_schema_migration_tables.php')->up();

    $authorizer = new class implements ActorOperationAuthorizer {
        public function assertAllowed(string $actor, string $operation): void
        {
        }
    };
    $types = PropertyTypeRegistry::builtIns();
    $audit = new AuditEventPipeline(new DefaultAuditRedactor(), [new class implements AuditSink {
        public function accepts(AuditEventDescriptor $descriptor): bool
        {
            return true;
        }

        public function write(AuditEvent $event): void
        {
        }
    }]);
    $storage = new VersionedStorage($connection, $types, $authorizer, $audit);
    $policies = new StorageSchemaEvolutionOwnerPolicyRegistry();
    $policies->seal();
    $evolution = new DatabaseStorageSchemaEvolution($connection, $types, $authorizer, $audit, $policies);
    $schemaId = 'docara.page.archived_move';
    $admin = 'user:admin:1';

    $v1 = $storage->registerSchemaVersion(migrationArchiveDefinition(false), null, $admin, 'schema-v1');

    // An archived record, an active one, and one archived then restored (active again).
    $archived = $storage->create('docara:page:archived', $v1->ref, ['title' => 'Архив'], $admin, 'create-archived')->version;
    $archived = $storage->transition('docara:page:archived', $archived->ref, $v1->ref, $archived->values, 'delete', 'user:editor:7', 'archive-it')->version;
    $active = $storage->create('docara:page:active', $v1->ref, ['title' => 'Живая'], $admin, 'create-active')->version;
    $restored = $storage->create('docara:page:restored', $v1->ref, ['title' => 'Вернули'], $admin, 'create-restored')->version;
    $restored = $storage->transition('docara:page:restored', $restored->ref, $v1->ref, $restored->values, 'delete', $admin, 'archive-restored')->version;
    $restored = $storage->transition('docara:page:restored', $restored->ref, $v1->ref, $restored->values, 'restore', $admin, 'restore-restored')->version;
    migrationArchiveExpect($archived->operation === RecordWriteRules::ARCHIVING_OPERATION && $restored->operation === 'restore', 'the records were not set up');

    /** @var array<string, list<StorageRecordVersion>> $historyBefore */
    $historyBefore = [];
    foreach ([$archived, $active, $restored] as $record) {
        $historyBefore[$record->ref->recordId] = $storage->readRecordHistory($schemaId, $record->ref->recordId, $admin)->versions;
    }

    $plan = $evolution->plan($v1->ref, migrationArchiveDefinition(true), $admin, 'plan-v2');
    migrationArchiveExpect($plan->recordCount === 3, 'the plan does not take every record');
    $result = $evolution->apply($plan->planRef, $plan->planHash, $admin, 'apply-v2');
    migrationArchiveExpect($result->migratedRecordCount === 3, 'the migration did not rewrite every record');

    $archivedAfter = $storage->readAdminCurrentVersion($schemaId, 'docara:page:archived', $admin);
    $activeAfter = $storage->readAdminCurrentVersion($schemaId, 'docara:page:active', $admin);
    $restoredAfter = $storage->readAdminCurrentVersion($schemaId, 'docara:page:restored', $admin);
    migrationArchiveExpect($archivedAfter !== null && $activeAfter !== null && $restoredAfter !== null, 'a migrated record is not read');

    // Every record was migrated: a new version at the target schema, with the values it had.
    foreach ([[$archived, $archivedAfter], [$active, $activeAfter], [$restored, $restoredAfter]] as [$before, $after]) {
        migrationArchiveExpect($after->ref->revision === $before->ref->revision + 1 && $after->schema->version === 2,
            'a record was not migrated to the target schema: ' . $before->ref->recordId);
        migrationArchiveExpect($after->values === $before->values && $after->contentHash === $before->contentHash,
            'the migration changed the values of ' . $before->ref->recordId);
    }

    // The archived record stays archived: its current version still reads as written by `delete`.
    migrationArchiveExpect($archivedAfter->operation === RecordWriteRules::ARCHIVING_OPERATION,
        'the migration took the record out of the archive: its current version was written by ' . $archivedAfter->operation);
    // The active ones stay active, the migration is the operation of their new version.
    migrationArchiveExpect($activeAfter->operation === 'schema_migration', 'an active record was migrated as ' . $activeAfter->operation);
    migrationArchiveExpect($restoredAfter->operation === 'schema_migration', 'a restored record was migrated as ' . $restoredAfter->operation);

    // The history before the migration is kept as it was: who archived it and when stay in the archiving version.
    foreach ($historyBefore as $recordId => $before) {
        $after = $storage->readRecordHistory($schemaId, $recordId, $admin)->versions;
        migrationArchiveExpect(count($after) === count($before) + 1, 'the history of ' . $recordId . ' lost or gained a version');
        $old = array_values(array_filter($after, static fn (StorageRecordVersion $version): bool => $version->schema->version === 1));
        migrationArchiveExpect(count($old) === count($before), 'the history of ' . $recordId . ' changed');
        foreach ($before as $index => $version) {
            $kept = array_values(array_filter($old, static fn (StorageRecordVersion $candidate): bool => $candidate->ref->revision === $version->ref->revision))[0] ?? null;
            migrationArchiveExpect($kept !== null && $kept->operation === $version->operation && $kept->createdBy === $version->createdBy
                && $kept->createdAt === $version->createdAt && $kept->contentHash === $version->contentHash,
                'the version ' . $version->ref->revision . ' of ' . $recordId . ' changed');
        }
    }
    $archiving = array_values(array_filter(
        $storage->readRecordHistory($schemaId, $archived->ref->recordId, $admin)->versions,
        static fn (StorageRecordVersion $version): bool => $version->ref->revision === 2,
    ))[0];
    migrationArchiveExpect($archiving->operation === 'delete' && $archiving->createdBy === 'user:editor:7',
        'the archiving version lost who archived the record');

    // The write guard still sees the archive: a change is refused, the restore writes it.
    $v2 = $storage->schemaVersion(new StorageSchemaVersionRef($schemaId, 2));
    try {
        $storage->compareAndSwap('docara:page:archived', $archivedAfter->ref, $v2->ref, ['title' => 'Правка'], $admin, 'edit-archived');
        throw new RuntimeException('a migrated archived record took a change');
    } catch (StorageRejected $exception) {
        migrationArchiveExpect($exception->reasonCode === RecordWriteRules::ARCHIVED_RECORD, 'reason mismatch: ' . $exception->reasonCode);
    }
    $back = $storage->transition('docara:page:archived', $archivedAfter->ref, $v2->ref, $archivedAfter->values, 'restore', $admin, 'restore-migrated')->version;
    migrationArchiveExpect($back->operation === 'restore' && $back->values === $archivedAfter->values, 'a migrated archived record did not restore');

    // The active records still take changes.
    $edited = $storage->compareAndSwap('docara:page:active', $activeAfter->ref, $v2->ref, ['title' => 'Живая', 'subtitle' => 'да'], $admin, 'edit-active')->version;
    migrationArchiveExpect($edited->operation === 'update', 'a migrated active record did not take a change');

    // The result says what was migrated, archived records among it.
    $resultRecords = $connection->table('larena_storage_schema_migration_result_records')->where('result_ref', $result->resultRef)->count();
    migrationArchiveExpect($resultRecords === 3, 'the migration result lists ' . $resultRecords . ' records');
} finally {
    Facade::clearResolvedInstances();
    foreach ([$path, $path . '-wal', $path . '-shm', $path . '-journal'] as $file) {
        @unlink($file);
    }
}

echo "SchemaMigrationKeepsArchiveTest passed.\n";
