<?php

declare(strict_types=1);

use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageRuleViolations;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordWriteRules;

// The write rules of a workbench storage (larena-specs storage write rules «Состав 1»): a structure descriptor's
// `rules` give the schema its create_only, unique, target_same, uniques and primary; a change that names no rules keeps
// them; a rule switched on over records that break it is refused with the report (В-5) and over clean records builds
// the keys; a reference of another owner, and a record under an archived owner, are refused at the record write.

require __DIR__ . '/StorageWorkbenchTest.php';

$rulesPath = tempnam(sys_get_temp_dir(), 'larena-workbench-write-rules-');
if (!is_string($rulesPath)) {
    throw new RuntimeException('write_rules_tempfile_failed');
}
$rulesOpened = workbenchOpen($rulesPath);
try {
    workbenchInstall();
    (require __DIR__ . '/../../database/migrations/platform/2026_12_11_000001_create_larena_storage_record_keys_table.php')->up();
    $runtime = workbenchRuntime($rulesOpened['connection']);
    $workbench = $runtime['workbench'];
    $connection = $rulesOpened['connection'];
    $scope = 'scope:tenant-alpha';
    $actor = 'actor:admin:alpha';
    $field = static fn (string $key, int $position, string $type = 'string', array $constraints = []): array => [
        'key' => $key, 'label' => ucfirst($key), 'position' => $position, 'type' => $type, 'type_version' => 1,
        'required' => false, 'visibility' => 'admin', 'constraints' => $constraints,
    ];
    $violation = static function (callable $call): array {
        try {
            $call();
        } catch (StorageValuesRejected $exception) {
            return array_map(static fn (array $one): string => $one['field'] . ':' . $one['rule'], $exception->violations);
        }
        throw new RuntimeException('not refused');
    };

    $workbench->createStructure($scope, ['structure_id' => 'workbench.clients', 'label' => 'Clients', 'fields' => [$field('name', 10)]], $actor);
    // A section's storage points to the section's storages, never to a package's schema (record@1 `target_schema_id`).
    try {
        $workbench->createStructure($scope, ['structure_id' => 'workbench.packaged', 'label' => 'Packaged',
            'fields' => [$field('client', 10, 'record', ['target_schema_id' => 'server_registration.client'])]], $actor);
        throw new RuntimeException('a section storage named a package schema');
    } catch (StorageRejected $exception) {
        workbenchExpect($exception->reasonCode === 'storage_workbench_structure_field_invalid', 'a section\'s storage names no package\'s schema');
    }
    $workbench->createStructure($scope, ['structure_id' => 'workbench.entities', 'label' => 'Entities',
        'fields' => [$field('title', 10), $field('client', 20, 'record', ['target_structure_id' => 'workbench.clients'])]], $actor);
    $contactFields = [
        $field('email', 10, 'email'),
        $field('client', 20, 'record', ['target_structure_id' => 'workbench.clients']),
        $field('entity', 30, 'record', ['target_structure_id' => 'workbench.entities']),
        $field('main', 40, 'boolean'),
    ];
    $contacts = $workbench->createStructure($scope, ['structure_id' => 'workbench.contacts', 'label' => 'Contacts', 'fields' => $contactFields,
        'rules' => ['fields' => ['email' => ['unique' => true, 'create_only' => true], 'client' => ['create_only' => true], 'entity' => ['target_same' => ['client']]],
            'primary' => ['field' => 'main', 'group' => ['client']]]], $actor);
    $schema = static fn () => $runtime['workbench']->readStructure($scope, 'workbench.contacts', $actor)->schema;
    $schemaVersion = static fn () => (new ReflectionProperty($workbench, 'storage'))->getValue($workbench)->schemaVersion($schema());
    workbenchExpect(($schemaVersion()->rules['primary']['field'] ?? null) === 'main', 'the descriptor\'s rules are the schema\'s');

    $alpha = $workbench->createRecord($scope, 'workbench.clients', ['name' => 'Альфа'], $actor);
    $beta = $workbench->createRecord($scope, 'workbench.clients', ['name' => 'Бета'], $actor);
    $alphaEntity = $workbench->createRecord($scope, 'workbench.entities', ['title' => 'ООО Альфа', 'client' => $alpha->recordId], $actor);
    $betaEntity = $workbench->createRecord($scope, 'workbench.entities', ['title' => 'ООО Бета', 'client' => $beta->recordId], $actor);
    $anna = $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'anna@example.test', 'client' => $alpha->recordId,
        'entity' => $alphaEntity->recordId, 'main' => true], $actor);
    workbenchExpect($violation(static fn () => $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'anna@example.test'], $actor))
        === ['email:' . RecordWriteRules::UNIQUE_TAKEN], 'a unique email is unique in the storage');
    workbenchExpect($violation(static fn () => $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'x@example.test', 'client' => $alpha->recordId,
        'entity' => $betaEntity->recordId], $actor)) === ['entity:' . RecordWriteRules::REFERENCE_FOREIGN], 'a legal entity of another client is refused');
    workbenchExpect($violation(static fn () => $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'y@example.test', 'client' => $alpha->recordId,
        'main' => true], $actor)) === ['main:' . RecordWriteRules::PRIMARY_TAKEN], 'a second main contact of a client is refused');
    workbenchExpect($violation(static fn () => $workbench->updateRecord($scope, 'workbench.contacts', $anna->recordId, $anna->revision,
        ['email' => 'anna2@example.test', 'client' => $alpha->recordId, 'entity' => $alphaEntity->recordId, 'main' => true], $actor))
        === ['email:' . RecordWriteRules::CREATE_ONLY], 'a create_only email is not changed');

    // A change that names no rules keeps them; the structure's fields change as before.
    $contacts = $workbench->readStructure($scope, 'workbench.contacts', $actor);
    $contacts = $workbench->updateStructure($scope, 'workbench.contacts', $contacts->version, ['structure_id' => 'workbench.contacts', 'label' => 'Contacts',
        'fields' => [...$contactFields, $field('phone', 50)]], $actor);
    workbenchExpect(($schemaVersion()->rules['primary']['group'] ?? null) === ['client'] && $connection->table(RecordWriteRules::KEYS)->count() === 2,
        'a structure change without rules keeps them, and the keys');
    // A field a rule is over is not removed while the rule is there.
    workbenchRejects(static fn () => $workbench->updateStructure($scope, 'workbench.contacts', $contacts->version, ['structure_id' => 'workbench.contacts',
        'label' => 'Contacts', 'fields' => [$contactFields[1], $contactFields[2], $contactFields[3], $field('phone', 50)]], $actor), 'storage_workbench_structure_field_removed');

    // A rule switched on over records that break it: refused with the report; once they are clean, the keys are built.
    $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'p1@example.test', 'phone' => '100'], $actor);
    $second = $workbench->createRecord($scope, 'workbench.contacts', ['email' => 'p2@example.test', 'phone' => '100'], $actor);
    $withPhone = ['fields' => ['email' => ['unique' => true, 'create_only' => true], 'client' => ['create_only' => true], 'entity' => ['target_same' => ['client']],
        'phone' => ['unique' => true]], 'primary' => ['field' => 'main', 'group' => ['client']]];
    try {
        $workbench->updateStructure($scope, 'workbench.contacts', $contacts->version, ['structure_id' => 'workbench.contacts', 'label' => 'Contacts',
            'fields' => [...$contactFields, $field('phone', 50)], 'rules' => $withPhone], $actor);
        throw new RuntimeException('a unique phone was switched on over two equal phones');
    } catch (StorageRuleViolations $exception) {
        workbenchExpect($exception->violations[0]['rule'] === 'phone' && $exception->violations[0]['records'] === 2,
            'the refusal names the rule and the records: ' . json_encode($exception->violations));
    }
    workbenchExpect(!isset($schemaVersion()->fields[5]['unique']), 'nothing changed');
    $workbench->updateRecord($scope, 'workbench.contacts', $second->recordId, $second->revision, ['email' => 'p2@example.test', 'phone' => '200'], $actor);
    $contacts = $workbench->updateStructure($scope, 'workbench.contacts', $contacts->version, ['structure_id' => 'workbench.contacts', 'label' => 'Contacts',
        'fields' => [...$contactFields, $field('phone', 50)], 'rules' => $withPhone], $actor);
    workbenchExpect($connection->table(RecordWriteRules::KEYS)->where('rule_key', 'phone')->count() === 2, 'over clean records the keys are built');

    // Under an archived owner nothing is written but the archiving; an old reference reads as it was.
    $workbench->archiveRecord($scope, 'workbench.clients', $alpha->recordId, $alpha->revision, $actor);
    workbenchExpect($violation(static fn () => $workbench->updateRecord($scope, 'workbench.contacts', $anna->recordId, $anna->revision,
        ['email' => 'anna@example.test', 'client' => $alpha->recordId, 'entity' => $alphaEntity->recordId, 'main' => true, 'phone' => '7'], $actor))
        === ['client:' . RecordWriteRules::OWNER_ARCHIVED], 'a contact of an archived client takes no change');
    $archived = $workbench->archiveRecord($scope, 'workbench.contacts', $anna->recordId, $anna->revision, $actor);
    workbenchExpect($archived->state === 'archived' && ($archived->values['client'] ?? null) === $alpha->recordId, 'but is archived, its reference kept');

    echo "Storage workbench write rules ok\n";
} finally {
    $rulesOpened['connection']->disconnect();
    @unlink($rulesPath);
}
