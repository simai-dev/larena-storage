<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/structure-role-schema.php';

use Larena\Core\Enums\OperationRiskClass;
use Larena\Core\Registry\CoreOperationProvider;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Storage\Registry\StorageOperationProvider;

// Storage's declarations load and every one of them binds to a descriptor. This
// is where a declaration that disagrees with its handler is caught: the registry
// refuses the pair and names the field.
$provider = new StorageOperationProvider();
$operations = $provider->operations();

larena_storage_role_assert(count($operations) === 51, 'waves A to E, batch 7 D2, the relation delete, the public list, the storage export and import, the encryption explain, the twelve of the TZ-against-code slice, the read of one record and the four of the records screen (T-039) declare fifty-one operations, got ' . count($operations));

$names = array_map(static fn (array $o): string => $o['declaration']->name, $operations);
sort($names);
larena_storage_role_assert($names === [
    'storage.encryption.explain',
    'storage.locale.coverage',
    'storage.locale.explain',
    'storage.locale.fallback_resolve',
    'storage.locale.read',
    'storage.locale.write',
    'storage.publication.archive',
    'storage.publication.explain',
    'storage.publication.head',
    'storage.publication.history',
    'storage.publication.publish',
    'storage.publication.schedule',
    'storage.publication.sweep',
    'storage.publication.unpublish',
    'storage.read.projection_explain',
    'storage.read.published_list',
    'storage.read.published_projection',
    'storage.read.resolve_key',
    'storage.record.archive',
    'storage.record.create',
    'storage.record.delete',
    'storage.record.history',
    'storage.record.list',
    'storage.record.read',
    'storage.record.restore',
    'storage.record.unarchive',
    'storage.record.update',
    'storage.record_list.explain',
    'storage.record_list.query',
    'storage.record_list.read',
    'storage.relation.define',
    'storage.relation.delete_record',
    'storage.relation.explain',
    'storage.relation.resolve',
    'storage.role.bind_structure',
    'storage.role.explain',
    'storage.role.list_structures',
    'storage.role.register',
    'storage.role.validate_structure',
    'storage.schema.diff',
    'storage.schema.register',
    'storage.schema.validate',
    'storage.schema_migration.dry_run',
    'storage.sitepack.export',
    'storage.sitepack.import',
    'storage.structure.archive',
    'storage.structure.purge',
    'storage.structure.restore',
    'storage.tree.ancestors',
    'storage.tree.children',
    'storage.tree.move',
], 'the declared names are the frozen ones: ' . implode(', ', $names));

foreach ($operations as $operation) {
    larena_storage_role_assert($operation['declaration']->package === 'larena/storage');
    larena_storage_role_assert(
        in_array($operation['handler_ref'], [
            'storage.handler.structure_role',
            'storage.handler.relation',
            'storage.handler.locale',
            'storage.handler.publication',
            'storage.handler.read_contract',
            'storage.handler.record',
            'storage.handler.sitepack',
            'storage.handler.encryption',
            'storage.handler.workbench',
            'storage.handler.schema',
        ], true),
        $operation['declaration']->name . ' binds to a storage handler',
    );
}

// Registering storage beside core gives one catalogue, which is the whole point:
// REST parity and the MCP projection read this one registry.
$registry = DeclaredOperationRegistry::fromProviders([new CoreOperationProvider(), $provider]);

// Storage's own count is asserted absolutely, because an operation appearing here
// without anyone noticing is what this test is for. Core's is derived, not
// asserted: a literal would break this suite every time core adds an operation,
// which is core's business and not Storage's. The claim that matters is that the
// two catalogues compose into one without either losing an entry.
$coreCount = count($registry->list('larena/core'));
larena_storage_role_assert(count($registry->list('larena/storage')) === 51, 'storage declares 51 operations');
larena_storage_role_assert($coreCount >= 22, 'core contributes at least the operations Batch 3 declared, got ' . $coreCount);
larena_storage_role_assert(
    count($registry->list()) === $coreCount + 51,
    'one catalogue holds both packages with nothing lost',
);

// The gates and risks survive into the registry.
$register = $registry->describe('storage.role.register');
larena_storage_role_assert($register->riskClass === OperationRiskClass::Change);
larena_storage_role_assert($register->reversible === true);
larena_storage_role_assert($register->transactional === true);
larena_storage_role_assert($register->idempotencyKey === 'role_ref');
larena_storage_role_assert($register->auditEvent === 'storage.role.registered');
larena_storage_role_assert($register->accessScope === 'storage.role.manage');
larena_storage_role_assert($register->receiptSchema !== null, 'a mutation declares its proposal receipt');

$explain = $registry->describe('storage.role.explain');
larena_storage_role_assert($explain->isRead());
larena_storage_role_assert($explain->auditEvent === null);
larena_storage_role_assert($explain->receiptSchema === null);

// The two access operation codes this wave adds are the ones the freeze names.
$scopes = [];
$unscoped = [];
foreach ($registry->list('larena/storage') as $declaration) {
    if ($declaration->accessScope === null) {
        $unscoped[] = $declaration->name;
        continue;
    }
    $scopes[$declaration->accessScope] = true;
}
sort($unscoped);

// Exactly the three public reads carry no access scope, by owner decision for the
// public site boundary: they return only published heads and public fields.
larena_storage_role_assert(
    $unscoped === ['storage.read.published_list', 'storage.read.published_projection', 'storage.read.resolve_key'],
    'only the three public reads are unscoped, got: ' . implode(', ', $unscoped),
);
ksort($scopes);
larena_storage_role_assert(
    array_keys($scopes) === [
        'storage.encryption.explain',
        'storage.locale.read',
        'storage.locale.write',
        'storage.publication.archive',
        'storage.publication.publish',
        'storage.publication.read',
        'storage.publication.schedule',
        'storage.publication.unpublish',
        'storage.read.public',
        'storage.record.create',
        'storage.record.delete',
        'storage.record.history.read',
        'storage.record.list',
        'storage.record.read',
        'storage.record.restore',
        'storage.record.update',
        'storage.relation.manage',
        'storage.relation.read',
        'storage.role.manage',
        'storage.role.read',
        'storage.schema.create',
        'storage.schema_migration.diff',
        'storage.sitepack.export',
        'storage.sitepack.import',
        'storage.workbench.record.archive',
        'storage.workbench.record.list',
        'storage.workbench.record.read',
        'storage.workbench.record.restore',
        'storage.workbench.structure.archive',
        'storage.workbench.structure.purge',
        'storage.workbench.structure.restore',
    ],
    'waves A to E use twelve access codes, batch 7 D2 adds record create and update, the storage export and import their own, the TZ-against-code slice the schema and workbench codes its actions already asked, the read of one record its own, the records screen (T-039) the list, history, archive and restore codes Storage asks: ' . implode(', ', array_keys($scopes)),
);

// Publish, unpublish, schedule and archive are four separate access codes, which is
// what lets an editor save and schedule without holding the right to publish.
$publicationScopes = [];
foreach (['publish', 'unpublish', 'schedule', 'archive'] as $transition) {
    $publicationScopes[] = (string) $registry->describe('storage.publication.' . $transition)->accessScope;
}
larena_storage_role_assert(
    count(array_unique($publicationScopes)) === 4,
    'the four transitions do not share an access code: ' . implode(', ', $publicationScopes),
);

// The sweep is bulk, so a human running it by hand is asked first.
larena_storage_role_assert(
    $registry->describe('storage.publication.sweep')->riskClass === OperationRiskClass::Bulk,
);

// A subtree move is bulk, so the confirmation policy always asks before it runs.
$move = $registry->describe('storage.tree.move');
larena_storage_role_assert($move->riskClass === OperationRiskClass::Bulk, 'a subtree move is a bulk change');
larena_storage_role_assert((new \Larena\Core\Runtime\RiskClassConfirmationPolicy())->requiresConfirmation($move));

// A traversal read never asks and never audits.
foreach (['storage.tree.children', 'storage.tree.ancestors', 'storage.relation.resolve'] as $read) {
    $declaration = $registry->describe($read);
    larena_storage_role_assert($declaration->isRead(), $read . ' is a read');
    larena_storage_role_assert($declaration->auditEvent === null);
}

// The TZ-against-code slice: a structure purge removes records for good, so it is irreversible and always asks; a
// schema registration cannot be taken back, so it asks too; archive and restore are reversible changes.
$purge = $registry->describe('storage.structure.purge');
larena_storage_role_assert($purge->riskClass === OperationRiskClass::Irreversible && $purge->reversible === false);
larena_storage_role_assert((new \Larena\Core\Runtime\RiskClassConfirmationPolicy())->requiresConfirmation($purge));
larena_storage_role_assert((new \Larena\Core\Runtime\RiskClassConfirmationPolicy())->requiresConfirmation($registry->describe('storage.schema.register')));
foreach (['storage.record.delete', 'storage.record.restore', 'storage.record.archive', 'storage.record.unarchive', 'storage.structure.archive', 'storage.structure.restore'] as $change) {
    $declaration = $registry->describe($change);
    larena_storage_role_assert($declaration->riskClass === OperationRiskClass::Change && $declaration->reversible, $change . ' is a reversible change');
    larena_storage_role_assert($declaration->receiptSchema !== null, $change . ' declares its proposal receipt');
}
foreach (['storage.record.list', 'storage.record.history', 'storage.record_list.query', 'storage.record_list.read', 'storage.record_list.explain', 'storage.schema.validate', 'storage.schema.diff', 'storage.schema_migration.dry_run'] as $read) {
    larena_storage_role_assert($registry->describe($read)->isRead(), $read . ' is a read');
}

echo "Storage operation declarations passed.\n";
