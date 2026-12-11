<?php

declare(strict_types=1);

use Larena\Access\Contracts\QueryScopeProvider;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Access\Integration\Auth\MachineIssuedTokenCeiling;
use Larena\Access\ValueObjects\AccessDecision;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Rest\Exceptions\ApiOperationException;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Contracts\OperationContext;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Audit\Runtime\DefaultAuditRedactor;
use Larena\Property\Runtime\PropertyTypeRegistry;
use Larena\Storage\Admin\StorageSchemaRecords;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Contracts\StorageRecordListQuery;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabaseAdminRecordTreeReader;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\View\SqliteStorageViewDdl;
use Larena\Storage\View\StorageViewRegistry;
use Larena\Storage\View\StorageViewSync;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/versioned-storage-fixture.php';

/*
 * T-039, the condition of the short tokens' door: Storage asks storage.record.* by the operation's name alone, so
 * «Сотрудник кабинета» — read, list, history, create, update — held them on every schema, and a server that may issue
 * short tokens could write through such a person into any storage. Through another server's short token a person now
 * reaches only the schemas their packages opened (ShortTokenSchemas, declared by the owning package); in a session the
 * same person, and an administrator always, are asked as before.
 */

final class ShortTokenSchemasTestScope implements QueryScopeProvider
{
    public function supports(string $resourceType, string $operation): bool
    {
        return $resourceType === 'storage.record' && $operation === 'storage.record.list';
    }

    public function scope(array $query, string $actor, string $operation, array $context = []): array
    {
        return $query;
    }

    public function explain(string $resourceType, string $actor, string $operation, array $context = []): AccessDecision
    {
        return AccessDecision::allow($operation, $actor, 'storage.record:all', 'test_scope_allowed');
    }
}

/** Whether the request in the test carries the short token's mark. */
final class ShortTokenSchemasTestRequest
{
    public bool $token = true;
}

$path = versionedStorageFixtureTempPath('larena-storage-short-token-schemas-');
$expect = versionedStorageFixtureExpect(...);
$closed = static function (callable $call, string $message) use ($expect): void {
    try {
        $call();
    } catch (AccessMutationRejected $refused) {
        $expect($refused->reasonCode === ShortTokenSchemas::REFUSAL, $message . ': ' . $refused->reasonCode);

        return;
    }
    throw new RuntimeException($message . ': not refused');
};
$invalid = static function (callable $call, string $code, string $message) use ($expect): void {
    try {
        $call();
    } catch (InvalidArgumentException $refused) {
        $expect($refused->getMessage() === $code, $message . ': ' . $refused->getMessage());

        return;
    }
    throw new RuntimeException($message . ': not refused');
};

const SHORT_TOKEN_STAFF = 'user:admin_identity:41';
const SHORT_TOKEN_ADMIN = 'user:admin_identity:1';

try {
    $connection = versionedStorageFixtureConnection($path);
    versionedStorageFixtureMigrate();
    $properties = PropertyTypeRegistry::builtIns();
    $fields = [
        ['key' => 'name', 'type' => 'string', 'type_version' => 1, 'required' => true, 'visibility' => 'admin', 'constraints' => ['min_length' => 1, 'max_length' => 200]],
    ];

    // The registration server's client schema (its package's), the site's pages and «Переадресации» (people's
    // storages, larena/storage) and another package's schema.
    $packageStorage = new VersionedStorage($connection, $properties, new PackageSchemaAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]));
    $packages = new PackageSchemaRegistration($packageStorage, $properties);
    $client = $packages->register('larena/server-registration', ['schema_id' => 'server_registration.client', 'owner_package' => 'larena/server-registration', 'fields' => $fields]);
    $other = $packages->register('larena/other', ['schema_id' => 'other.notes', 'owner_package' => 'larena/other', 'fields' => $fields]);
    $schemaAdmin = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer(['storage.schema.create']));
    $pages = $schemaAdmin->registerSchemaVersion(['schema_id' => 'site.pages', 'owner_package' => 'larena/storage', 'fields' => $fields], null, SHORT_TOKEN_ADMIN);
    $redirects = $schemaAdmin->registerSchemaVersion(['schema_id' => 'site.redirects', 'owner_package' => 'larena/storage', 'fields' => $fields], null, SHORT_TOKEN_ADMIN);

    // The person acts through a short token issued to another server's machine; the administrator signs in.
    $request = new ShortTokenSchemasTestRequest();
    $schemas = new ShortTokenSchemas($connection, static function (string $actor) use ($request): ?string {
        return $request->token && $actor === SHORT_TOKEN_STAFF ? 'service:cabinet' : null;
    });

    // 1. The package declares its own schema; nobody opens a people's storage, a workbench storage or another's schema.
    $schemas->open('larena/server-registration', 'server_registration.client');
    $schemas->open('larena/server-registration', 'server_registration.client');
    $invalid(static fn () => $schemas->open('larena/storage', 'site.pages'), 'storage_short_token_schema_reserved', 'larena/storage opens nothing');
    $invalid(static fn () => $schemas->open('larena/server-registration', 'workbench.redirects'), 'storage_short_token_schema_reserved', 'a workbench storage');
    $invalid(static fn () => $schemas->open('larena/other', 'server_registration.client'), 'storage_short_token_schema_owner_mismatch', 'opened by another package');
    $invalid(static fn () => $schemas->open('Not a package', 'x.y'), 'storage_short_token_schema_invalid', 'a bad package name');
    // A declaration naming a schema the package does not own opens nothing.
    $schemas->open('larena/server-registration', 'site.redirects');
    $schemas->open('larena/server-registration', 'other.notes');
    $expect($schemas->isOpen('server_registration.client'), 'the package\'s own schema is open');
    $expect(!$schemas->isOpen('site.redirects') && !$schemas->isOpen('other.notes') && !$schemas->isOpen('site.pages'), 'a schema of somebody else stays closed');

    // «Сотрудник кабинета»'s record rights, held on every schema by their names.
    $staffRights = ['storage.record.read', 'storage.record.list', 'storage.record.history.read', 'storage.record.create', 'storage.record.update'];
    $audit = new VersionedStorageFixtureAuditSink();
    $storage = new VersionedStorage($connection, $properties, new VersionedStorageFixtureAuthorizer($staffRights),
        new AuditEventPipeline(new DefaultAuditRedactor(), [$audit]), new ShortTokenSchemasTestScope(), 's-storage-short-token-cursor-key-32-bytes-min',
        shortTokenSchemas: $schemas);

    // 2. Through the token: the client schema read and written, its history and its list.
    $created = $storage->create('client:1', $client->ref, ['name' => 'ООО Ромашка'], SHORT_TOKEN_STAFF);
    $updated = $storage->compareAndSwap('client:1', $created->ref(), $client->ref, ['name' => 'ООО Ромашка-2'], SHORT_TOKEN_STAFF);
    $expect($storage->readAdminCurrentVersion('server_registration.client', 'client:1', SHORT_TOKEN_STAFF)?->values['name'] === 'ООО Ромашка-2', 'reads the client');
    $expect($storage->readAdminVersion($updated->ref(), SHORT_TOKEN_STAFF)->ref->revision === 2, 'reads a version');
    $expect(count($storage->readAdminCurrentVersions('server_registration.client', [$created->ref()->recordId], SHORT_TOKEN_STAFF)) === 1, 'reads a batch');
    $expect(count($storage->readRecordHistory('server_registration.client', $created->ref()->recordId, SHORT_TOKEN_STAFF)->versions) === 2, 'reads its history');
    $expect(count($storage->listCurrentRecords(new StorageRecordListQuery('server_registration.client'), SHORT_TOKEN_STAFF)->items) === 1, 'lists the clients');

    // 3. Through the token: the pages, «Переадресации» and another package's schema are refused, nothing written.
    $admin = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer());
    $page = $admin->create('page:1', $pages->ref, ['name' => 'Главная'], SHORT_TOKEN_ADMIN);
    $written = $connection->table('larena_storage_record_versions')->count();
    foreach ([$pages, $redirects, $other] as $closedSchema) {
        $id = $closedSchema->ref->schemaId;
        $closed(static fn () => $storage->create('x:1', $closedSchema->ref, ['name' => 'x'], SHORT_TOKEN_STAFF), 'creates in ' . $id);
        $closed(static fn () => $storage->readAdminCurrentVersion($id, 'page:1', SHORT_TOKEN_STAFF), 'reads ' . $id);
        $closed(static fn () => $storage->listCurrentRecords(new StorageRecordListQuery($id), SHORT_TOKEN_STAFF), 'lists ' . $id);
    }
    $closed(static fn () => $storage->compareAndSwap('page:1', $page->ref(), $pages->ref, ['name' => 'Взлом'], SHORT_TOKEN_STAFF), 'updates a page');
    $closed(static fn () => $storage->readAdminVersion($page->ref(), SHORT_TOKEN_STAFF), 'reads a page version');
    $closed(static fn () => $storage->readAdminCurrentVersions('site.pages', [$page->ref()->recordId], SHORT_TOKEN_STAFF), 'reads pages in a batch');
    $closed(static fn () => $storage->readRecordHistory('site.pages', $page->ref()->recordId, SHORT_TOKEN_STAFF), 'reads a page\'s history');
    $expect($connection->table('larena_storage_record_versions')->count() === $written, 'nothing written to a closed schema');

    // 4. The same person in a session (no token) and the administrator are asked as before: every schema.
    $request->token = false;
    $expect($storage->readAdminCurrentVersion('site.pages', 'page:1', SHORT_TOKEN_STAFF)?->values['name'] === 'Главная', 'without the token, as before');
    $request->token = true;
    $adminStorage = new VersionedStorage($connection, $properties, new VersionedStorageFixtureAuthorizer(),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), new ShortTokenSchemasTestScope(), 's-storage-short-token-cursor-key-32-bytes-min',
        shortTokenSchemas: $schemas);
    $adminStorage->compareAndSwap('page:1', $page->ref(), $pages->ref, ['name' => 'Главная-2'], SHORT_TOKEN_ADMIN);
    $adminStorage->create('redirect:1', $redirects->ref, ['name' => '/old'], SHORT_TOKEN_ADMIN);
    $expect(count($adminStorage->listCurrentRecords(new StorageRecordListQuery('site.pages'), SHORT_TOKEN_ADMIN)->items) === 1
        && count($adminStorage->listCurrentRecords(new StorageRecordListQuery('server_registration.client'), SHORT_TOKEN_ADMIN)->items) === 1, 'the administrator lists every schema');
    // Without a registry given, a versioned storage opens nothing to such a token (fail closed) and is the same for others.
    $bare = versionedStorageFixtureStorage($connection, new VersionedStorageFixtureAuthorizer($staffRights));
    $expect($bare->readAdminCurrentVersion('site.pages', 'page:1', SHORT_TOKEN_STAFF) !== null, 'a storage without the registry reads as before for a person without a token mark');

    // 5. The schemas' screens: through the token only the open schema is listed and offered; the search refuses others.
    $screens = new StorageSchemaScreens();
    foreach (['server_registration.client', 'site.redirects', 'other.notes'] as $id) {
        $screens->register(['schema_id' => $id, 'label' => $id]);
    }
    $search = new DatabaseStorageRecordSearch($connection, $properties, new VersionedStorageFixtureAuthorizer($staffRights), $storage,
        new StorageViewSync($connection, new StorageViewRegistry($connection, 0.0), new SqliteStorageViewDdl($connection)), shortTokenSchemas: $schemas);
    $records = new StorageSchemaRecords($screens, $storage, $search, new VersionedStorageFixtureAuthorizer($staffRights), null, $schemas);
    $expect($records->schemaIdsFor(SHORT_TOKEN_STAFF) === ['server_registration.client'], 'the list shows only the open schema: ' . implode(',', $records->schemaIdsFor(SHORT_TOKEN_STAFF)));
    $expect(count($records->schemaIdsFor(SHORT_TOKEN_ADMIN)) === 3, 'the administrator sees every declared schema');
    $expect($records->may(SHORT_TOKEN_STAFF, 'storage.record.create', 'server_registration.client')
        && !$records->may(SHORT_TOKEN_STAFF, 'storage.record.create', 'site.redirects')
        && $records->may(SHORT_TOKEN_ADMIN, 'storage.record.create', 'site.redirects'), 'create is offered on the open schema only');
    $closed(static fn () => $records->structure('scope:main', 'site.redirects', SHORT_TOKEN_STAFF), 'the redirects\' list');
    $closed(static fn () => $search->search(new \Larena\Storage\Contracts\StorageRecordSearchQuery('site.pages'), SHORT_TOKEN_STAFF), 'the pages\' search');

    // 5a. The tree of records (the admin's pages tree, its levels, lineage, counts, search) is closed the same way.
    $tree = new DatabaseAdminRecordTreeReader($connection, new VersionedStorageFixtureAuthorizer($staffRights), null, null, $schemas);
    $closed(static fn () => $tree->tree('site.pages', 'site_tree_parent', SHORT_TOKEN_STAFF), 'the pages\' tree');
    $closed(static fn () => $tree->countUpTo('site.pages', SHORT_TOKEN_STAFF, 10), 'the pages\' count');
    $closed(static fn () => $tree->lineage('site.pages', 'site_tree_parent', SHORT_TOKEN_STAFF, $page->ref()->recordId), 'a page\'s lineage');
    $closed(static fn () => $tree->level('site.pages', 'site_tree_parent', SHORT_TOKEN_STAFF, null, 0, 10), 'a level of the pages');
    $closed(static fn () => $tree->liveCountBelow('site.pages', 'site_tree_parent', SHORT_TOKEN_STAFF, $page->ref()->recordId), 'the pages below one');
    $closed(static fn () => $tree->search('site.pages', 'site_tree_parent', SHORT_TOKEN_STAFF, 'Глав', 0, 10), 'the pages\' tree search');
    $expect($tree->countUpTo('server_registration.client', SHORT_TOKEN_STAFF, 10) === 1, 'the open schema\'s tree is read');
    $expect($tree->countUpTo('site.pages', SHORT_TOKEN_ADMIN, 10) === 1, 'the administrator reads the pages\' tree');

    // 5b. A job queued through such a token runs under the mark it carries (Access's own resolver, no test closure):
    // the closed schema stays closed in the job, the open one is written.
    $queued = new ShortTokenSchemas($connection);
    $queued->open('larena/server-registration', 'server_registration.client');
    $jobStorage = new VersionedStorage($connection, $properties, new VersionedStorageFixtureAuthorizer($staffRights),
        new AuditEventPipeline(new DefaultAuditRedactor(), [new VersionedStorageFixtureAuditSink()]), shortTokenSchemas: $queued);
    $mark = SHORT_TOKEN_STAFF . '|service:cabinet';
    $closed(static fn () => MachineIssuedTokenCeiling::within($mark, static fn () => $jobStorage->create('page:9', $pages->ref, ['name' => 'x'], SHORT_TOKEN_STAFF)),
        'a queued job writes a page');
    $closed(static fn () => MachineIssuedTokenCeiling::within($mark, static fn () => $jobStorage->readAdminCurrentVersion('site.pages', 'page:1', SHORT_TOKEN_STAFF)),
        'a queued job reads a page');
    MachineIssuedTokenCeiling::within($mark, static fn () => $jobStorage->create('client:9', $client->ref, ['name' => 'ООО Из очереди'], SHORT_TOKEN_STAFF));
    $expect($jobStorage->readAdminCurrentVersion('server_registration.client', 'client:9', SHORT_TOKEN_STAFF) !== null, 'a queued job writes a client');
    $expect($jobStorage->readAdminCurrentVersion('site.pages', 'page:1', SHORT_TOKEN_STAFF) !== null, 'outside the job no mark: as before');

    // 5c. The ids of a page's ancestors: refused for the person named through the token, and, with nobody named, while
    // a token's mark is in force; read as before otherwise.
    $closed(static fn () => $tree->ancestorIds('site.pages', 'site_tree_parent', $page->ref()->recordId, SHORT_TOKEN_STAFF), 'a page\'s ancestors for the person');
    // This fixture has no tree edges table: a read past the check is a query refused by the database, not by the check.
    $reached = static function (callable $call, string $message) use ($expect): void {
        try {
            $call();
        } catch (AccessMutationRejected $refused) {
            $expect(false, $message . ': refused ' . $refused->reasonCode);
        } catch (\Illuminate\Database\QueryException) {
        }
    };
    $reached(static fn () => $tree->ancestorIds('site.pages', 'site_tree_parent', $page->ref()->recordId, SHORT_TOKEN_ADMIN), 'the administrator reads the ancestors');
    $reached(static fn () => $tree->ancestorIds('server_registration.client', 'site_tree_parent', $created->ref()->recordId, SHORT_TOKEN_STAFF), 'the open schema\'s ancestors');
    $marked = new DatabaseAdminRecordTreeReader($connection, new VersionedStorageFixtureAuthorizer($staffRights), null, null, $queued);
    $closed(static fn () => MachineIssuedTokenCeiling::within($mark, static fn () => $marked->ancestorIds('site.pages', 'site_tree_parent', $page->ref()->recordId)),
        'a page\'s ancestors with nobody named under a token\'s mark');
    $reached(static fn () => $marked->ancestorIds('site.pages', 'site_tree_parent', $page->ref()->recordId), 'with nobody named and no mark: as before');

    // 5d. Over REST a closed schema answers the same whether the record, or the schema itself, is there: 403 before any
    // head or record is looked up (no 404 that would tell a record in a closed schema apart).
    $rest = new \Larena\Rest\Registry\MutableOperationHandlerRegistry();
    RecordApiHandlers::register(
        $rest,
        static fn (): RecordOperationHandlers => new RecordOperationHandlers($storage, null, null, $connection, null, $schemas),
        static fn (): \Larena\Storage\Contracts\VersionedStorage => $storage,
    );
    $restCall = static function (string $key, array $input, string $actor) use ($rest): array {
        $handler = $rest->get($key);
        if (!is_callable($handler)) {
            throw new RuntimeException($key . ' has no handler');
        }
        try {
            return ['ok' => $handler($input, new OperationDescriptor(name: $key, executionMode: OperationExecutionMode::Sync, accessScope: $key),
                new OperationContext($actor, bin2hex(random_bytes(16))))];
        } catch (ApiOperationException $refusal) {
            return ['status' => $refusal->httpStatus, 'error' => $refusal->errorCode];
        }
    };
    $denied = ['status' => 403, 'error' => 'access_denied'];
    $existing = $page->ref()->recordId;
    $missing = 'record-' . str_repeat('0', 32);
    $put = static fn (string $schema, string $record): array => ['path' => ['record_id' => $record],
        'body' => ['schema_id' => $schema, 'expected_revision' => 1, 'values' => [['key' => 'name', 'value' => 'x']], 'reason' => 'проверка']];
    foreach ([[RecordApiHandlers::UPDATE, $put('site.pages', $existing), $put('site.pages', $missing)],
        [RecordApiHandlers::READ, ['query' => ['schema_id' => 'site.pages', 'record_id' => $existing]], ['query' => ['schema_id' => 'site.pages', 'record_id' => $missing]]],
        [RecordApiHandlers::HISTORY, ['path' => ['record_id' => $existing], 'query' => ['schema_id' => 'site.pages']], ['path' => ['record_id' => $missing], 'query' => ['schema_id' => 'site.pages']]],
        [RecordApiHandlers::ARCHIVE, ['path' => ['record_id' => $existing], 'body' => ['schema_id' => 'site.pages', 'expected_revision' => 1, 'reason' => 'проверка']],
            ['path' => ['record_id' => $missing], 'body' => ['schema_id' => 'site.pages', 'expected_revision' => 1, 'reason' => 'проверка']]],
    ] as [$key, $there, $notThere]) {
        $a = $restCall($key, $there, SHORT_TOKEN_STAFF);
        $b = $restCall($key, $notThere, SHORT_TOKEN_STAFF);
        $expect($a === $denied && $b === $denied, $key . ': the same 403 for a record that is there and one that is not: ' . json_encode([$a, $b]));
    }
    // A schema that is not there at all answers the same too; the list and a create as well.
    $expect($restCall(RecordApiHandlers::READ, ['query' => ['schema_id' => 'nowhere.at_all', 'record_id' => $missing]], SHORT_TOKEN_STAFF) === $denied
        && $restCall(RecordApiHandlers::LIST, ['query' => ['schema_id' => 'site.pages']], SHORT_TOKEN_STAFF) === $denied
        && $restCall(RecordApiHandlers::CREATE, ['body' => ['schema_id' => 'site.pages', 'owner_ref' => 'page:x', 'values' => [['key' => 'name', 'value' => 'x']]]], SHORT_TOKEN_STAFF) === $denied,
        'an unknown schema, the list and a create answer the same 403');
    // Without the token (and on the open schema) the answers are as before: 404 for a record that is not there.
    $expect($restCall(RecordApiHandlers::READ, ['query' => ['schema_id' => 'site.pages', 'record_id' => $missing]], SHORT_TOKEN_ADMIN) === ['status' => 404, 'error' => 'storage_record_unknown']
        && $restCall(RecordApiHandlers::READ, ['query' => ['schema_id' => 'server_registration.client', 'record_id' => $missing]], SHORT_TOKEN_STAFF) === ['status' => 404, 'error' => 'storage_record_unknown'],
        'a missing record is still 404 where the schema is reached');

    // 6. A mark that cannot be read is taken as present: nothing closed is reached.
    $broken = new ShortTokenSchemas($connection, static fn (string $actor): ?string => throw new RuntimeException('no request'));
    $expect(!$broken->reaches(SHORT_TOKEN_ADMIN, 'site.pages'), 'an unreadable mark closes');

    echo "ShortTokenSchemasTest passed\n";
} finally {
    @unlink($path);
}
