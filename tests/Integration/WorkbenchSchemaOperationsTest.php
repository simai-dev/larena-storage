<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Runtime\SchemaOperationHandlers;
use Larena\Storage\Runtime\WorkbenchOperationHandlers;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/storage-view-fixture.php';
require_once __DIR__ . '/../Support/storage-operation-runtime.php';

// The actions the code had under other names, run through the declared registry under the names of the TZ
// (the TZ-against-code slice 2026-12-06): the record list, record read, record archive and restore, the structure
// archive, restore and purge, the schema registration, its check and the comparison with a changed definition, and
// the explanation of how a record list is answered. Each asks the access code the workbench or storage already asks,
// and a person without it gets nothing.
$expect = larena_storage_operation_expect(...);
$payload = larena_storage_operation_payload(...);

$path = tempnam(sys_get_temp_dir(), 'larena-storage-operations-');
if (!is_string($path)) {
    throw new RuntimeException('storage_operations_tempfile_failed');
}
$container = new Container();
$capsule = new Capsule($container);
$capsule->addConnection(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
$capsule->setAsGlobal();
$connection = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $connection->getSchemaBuilder());
Facade::clearResolvedInstances();
Schema::swap($connection->getSchemaBuilder());

try {
    storageViewInstall($connection);
    (require __DIR__ . '/../../database/migrations/platform/2026_09_26_000001_create_larena_storage_structure_role_tables.php')->up();
    (require __DIR__ . '/../../database/migrations/platform/2026_09_27_000001_create_larena_storage_record_relations_table.php')->up();
    $actor = 'actor:admin:alpha';
    $scope = 'scope:tenant-alpha';
    $stranger = 'actor:stranger';
    $runtime = storageViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
    $workbench = $runtime['workbench'];
    $ops = larena_storage_operation_runtime([
        'storage.handler.workbench' => static fn (): WorkbenchOperationHandlers => new WorkbenchOperationHandlers($workbench),
        'storage.handler.schema' => static fn (): SchemaOperationHandlers => new SchemaOperationHandlers($runtime['storage'], $runtime['evolution'], PropertyTypeRegistry::builtIns()),
    ], $connection, [$stranger], $actor);
    $asked = static function (callable $call) use ($ops): array {
        $ops->gate->asked = [];
        $call();

        return $ops->gate->asked;
    };

    $workbench->createStructure($scope, ['structure_id' => 'workbench.clients', 'label' => 'Clients', 'fields' => [
        storageViewField('name', 10, 'string', ['max_length' => 100], true),
        storageViewField('city', 20, 'string', ['max_length' => 100]),
    ]], $actor);
    $anna = $workbench->createRecord($scope, 'workbench.clients', ['name' => 'Anna', 'city' => 'Kazan'], $actor);
    $workbench->createRecord($scope, 'workbench.clients', ['name' => 'Boris', 'city' => 'Omsk'], $actor);
    $structure = ['scope_ref' => $scope, 'structure_id' => 'workbench.clients'];

    // storage.record_list.query: the workbench list, with its filters, under storage.workbench.record.list.
    $all = null;
    $codes = $asked(static function () use ($ops, $structure, &$all): void {
        $all = $ops->run('storage.record_list.query', $structure);
    });
    $all = $payload($all, 'storage.record_list.query');
    $expect($codes === ['storage.workbench.record.list'], 'the list asks storage.workbench.record.list');
    $expect(count($all['records']) === 2 && $all['matched_count'] === 2, 'both records are listed: ' . json_encode($all));
    $filtered = $payload($ops->run('storage.record_list.query', $structure + ['filters' => ['name' => ['operator' => 'eq', 'value' => 'Anna']]]), 'query');
    $expect(array_column($filtered['records'], 'record_id') === [$anna->recordId], 'the filter keeps Anna only');
    $expect(!$ops->run('storage.record_list.query', $structure + ['limit' => 101])->successful(), 'a limit above the workbench limit is refused');
    $expect(!$ops->run('storage.record_list.query', $structure, $stranger)->successful(), 'a stranger lists nothing');

    // storage.record_list.read: one record with its values.
    $read = $payload($ops->run('storage.record_list.read', $structure + ['record_id' => $anna->recordId]), 'read');
    $expect($read['record']['values']['name'] === 'Anna' && $read['record']['state'] === 'active', 'Anna reads back');
    $expect(!$ops->run('storage.record_list.read', $structure + ['record_id' => 'record-absent'])->successful(), 'an unknown record is refused');

    // storage.record_list.explain: the list answers from the витрина, the fields carry their filter operators.
    $explained = $payload($ops->run('storage.record_list.explain', $structure), 'explain');
    $expect($explained['source'] === 'view' && $explained['access']['operation'] === 'storage.workbench.record.list', 'the list is explained as a витрина read');
    $expect($explained['path'] === ($explained['view_state'] === 'ready' ? 'view' : 'view_build_first'), 'the path follows the витрина state: ' . json_encode($explained));
    $byKey = array_column($explained['fields'], null, 'key');
    $expect(in_array('eq', $byKey['name']['operators'], true), 'a string field filters by eq');
    $expect(!$ops->run('storage.record_list.explain', $structure, $stranger)->successful(), 'a stranger gets no explanation');

    // storage.record.delete and storage.record.restore: the workbench archive and restore, at the expected revision.
    $record = $structure + ['record_id' => $anna->recordId];
    $expect(!$ops->run('storage.record.delete', $record + ['expected_revision' => $anna->revision], $stranger)->successful(), 'a stranger archives nothing');
    $deleted = null;
    $codes = $asked(static function () use ($ops, $record, $anna, &$deleted): void {
        $deleted = $ops->run('storage.record.delete', $record + ['expected_revision' => $anna->revision]);
    });
    $deleted = $payload($deleted, 'storage.record.delete');
    $expect($codes === ['storage.workbench.record.archive'], 'archiving asks storage.workbench.record.archive');
    $expect($deleted['record']['state'] === 'archived' && $deleted['record']['revision'] === $anna->revision + 1, 'the record is archived as its next revision');
    $expect(!$ops->run('storage.record.delete', $record + ['expected_revision' => $anna->revision])->successful(), 'a stale revision is refused');
    $restored = $payload($ops->run('storage.record.restore', $record + ['expected_revision' => $deleted['record']['revision']]), 'restore');
    $expect($restored['record']['state'] === 'active', 'the record is restored');
    $proposal = $ops->runtime->propose('storage.record.delete', StorageOperationTestRuntime::context($actor, $record + ['expected_revision' => 3]));
    $expect($proposal->successful() && $proposal->payload['receipt']['intended_change']['kind'] === 'archive_record', 'an archive can be proposed');

    // storage.structure.archive, .restore and .purge: at the expected version; the purge only with a confirmation.
    $current = $workbench->readStructure($scope, 'workbench.clients', $actor);
    $archived = $payload($ops->run('storage.structure.archive', $structure + ['expected_version' => $current->version]), 'archive');
    $expect($archived['structure']['archived'] === true, 'the structure is archived');
    $expect(!$ops->run('storage.structure.archive', $structure + ['expected_version' => $archived['structure']['version']])->successful(), 'an archived structure is not archived again');
    $back = $payload($ops->run('storage.structure.restore', $structure + ['expected_version' => $archived['structure']['version']]), 'restore');
    $expect($back['structure']['archived'] === false, 'the structure is restored');
    $again = $payload($ops->run('storage.structure.archive', $structure + ['expected_version' => $back['structure']['version']]), 'archive');
    $purge = $structure + ['expected_version' => $again['structure']['version']];
    $unconfirmed = $ops->run('storage.structure.purge', $purge);
    $expect(!$unconfirmed->successful() && ($unconfirmed->runtimeTrace['decision_reason'] ?? null) === 'approval_required', 'a purge runs only against an approved proposal');
    $expect(!$ops->confirmed('storage.structure.purge', $purge, $stranger)->successful(), 'a stranger purges nothing');
    $purged = $payload($ops->confirmed('storage.structure.purge', $purge), 'purge');
    $expect($purged['purged']['structure_purged'] === true && $purged['purged']['record_count'] === 2, 'the structure goes with its records: ' . json_encode($purged));
    $expect(!$ops->run('storage.record_list.query', $structure)->successful(), 'a purged structure lists nothing');

    // storage.schema.validate: an accepted definition and a refused one, nothing written.
    $definition = ['schema_id' => 'site.notes', 'owner_package' => 'larena/storage', 'fields' => [
        ['key' => 'title', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'public', 'constraints' => []],
    ]];
    $valid = $payload($ops->run('storage.schema.validate', ['definition' => $definition]), 'validate');
    $expect($valid['valid'] === true && $valid['schema_id'] === 'site.notes' && $valid['field_count'] === 1, 'the definition is accepted');
    $invalid = $payload($ops->run('storage.schema.validate', ['definition' => ['unknown' => true] + $definition]), 'validate');
    $expect($invalid['valid'] === false && $invalid['reason_code'] === 'storage_schema_definition_unknown_key', 'an unknown key is named: ' . json_encode($invalid));
    $expect($connection->table('larena_storage_schemas')->where('schema_id', 'site.notes')->doesntExist(), 'validating writes nothing');

    // storage.schema.register: a schema version cannot be taken back, so it runs only confirmed; twice is refused.
    $expect(!$ops->run('storage.schema.register', ['definition' => $definition])->successful(), 'a registration needs a confirmation');
    $expect(!$ops->confirmed('storage.schema.register', ['definition' => $definition], $stranger)->successful(), 'a stranger registers nothing');
    $registered = null;
    $codes = $asked(static function () use ($ops, $definition, &$registered): void {
        $registered = $ops->confirmed('storage.schema.register', ['definition' => $definition]);
    });
    $registered = $payload($registered, 'storage.schema.register');
    $expect($registered['schema']['schema_id'] === 'site.notes' && $registered['schema']['schema_version'] === 1, 'the schema is registered at version 1');
    $expect(array_unique($codes) === ['storage.schema.create'], 'registration asks storage.schema.create');
    $expect(!$ops->confirmed('storage.schema.register', ['definition' => $definition])->successful(), 'the same schema twice is refused');

    // storage.schema.diff and storage.schema_migration.dry_run: the analysis of a changed definition, no plan written.
    $candidate = $definition;
    $candidate['fields'][] = ['key' => 'body', 'type' => 'string', 'type_version' => 1, 'required' => false, 'visibility' => 'public', 'constraints' => []];
    foreach (['storage.schema.diff', 'storage.schema_migration.dry_run'] as $operation) {
        $report = $payload($ops->run($operation, ['schema_id' => 'site.notes', 'schema_version' => 1, 'definition' => $candidate]), $operation);
        $expect($report['compatible'] === true && $report['added_optional_field_count'] === 1 && $report['target_version'] === 2, $operation . ' reports an added optional field: ' . json_encode($report));
        $expect(!$ops->run($operation, ['schema_id' => 'site.notes', 'schema_version' => 1, 'definition' => $candidate], $stranger)->successful(), 'a stranger compares nothing');
    }
    $required = $definition;
    $required['fields'][] = ['key' => 'body', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'public', 'constraints' => []];
    $refused = $payload($ops->run('storage.schema_migration.dry_run', ['schema_id' => 'site.notes', 'schema_version' => 1, 'definition' => $required]), 'dry run');
    $expect($refused['compatible'] === false && $refused['reason_codes'] !== [], 'a new required field is not a compatible change: ' . json_encode($refused));
    $expect($connection->table('larena_storage_schema_migration_plans')->count() === 0, 'neither writes a migration plan');
} finally {
    @unlink($path);
}

echo "Workbench and schema operations passed.\n";
