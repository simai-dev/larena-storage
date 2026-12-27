<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use ArrayObject;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Contracts\QueryScopeProvider;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Storage\Compatibility\Audit\AuditStorageSecurityEventSink;
use Larena\Storage\Contracts\CompositionWriteCanonical;
use Larena\Storage\Contracts\CompositionWriteCheck;
use Larena\Storage\Contracts\StoragePublicProjection;
use Larena\Storage\Contracts\StorageRecordHistoryPage;
use Larena\Storage\Contracts\StorageRecordListItem;
use Larena\Storage\Contracts\StorageRecordListPage;
use Larena\Storage\Contracts\StorageRecordListQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageRecordVersionRef;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Storage\Contracts\StorageWriteResult;
use Larena\Storage\Contracts\VersionedStorage as VersionedStorageContract;
use Larena\Storage\Encryption\StorageEncryptionPolicy;
use Larena\Storage\Encryption\StorageFieldSealer;
use Larena\Storage\Exceptions\DatabaseFailure;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StoragePersistenceFailed;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Licensing\StorageDataWrites;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\SchemaEvolution\StorageRecordConverter;
use Larena\Storage\SiteRedirect\RightsAskedOnce;
use Larena\Storage\View\Site\PublishedSiteViewRegistry;
use Larena\Storage\View\StorageViewSync;
use stdClass;
use Throwable;
use Larena\Storage\Exceptions\RelationRejected;

/**
 * Encrypted fields («Шифровать»): a write seals them after its values are validated (StorageFieldSealer) and stores
 * envelopes only; content hashes are over the stored form. Every read here returns the envelopes as stored;
 * plaintext leaves Storage only through StorageFieldReveal. The витрина is written without the encrypted fields, and
 * a list refuses to filter by one (storage_field_encrypted_filter_unsupported).
 */
final readonly class VersionedStorage implements VersionedStorageContract
{
    private const RECORD_LIST_RESOURCE_TYPE = 'storage.record';
    // One purge runs in a single transaction; it matches the workbench scan limit.
    private const PURGE_LIMIT = 5000;
    private const PURGE_CHUNK = 500;
    /** One batch read of current versions ({@see self::readAdminCurrentVersions()}) takes at most this many records. */
    public const MAX_BATCH_READ = 500;
    /** The longest reason of a change, in characters. */
    public const CHANGE_REASON_MAX = 500;
    /** The most records a group of switchPrimary() may hold. */
    public const PRIMARY_GROUP_LIMIT = 1000;
    /** Records in one statement of updateTogether(). */
    private const TOGETHER = 100;

    /** The field of a record its list is limited to a scope by. */
    private const RECORD_SCOPE_FIELD = 'scope_ref';

    private SchemaDefinitionNormalizer $normalizer;
    private StorageSecurityEventSink $securityEvents;
    private StorageRecordConverter $converter;
    /** @var ArrayObject<string, true> the changes whose references the writer has locked already (lockReferenceTargets()) */
    private ArrayObject $targetsTaken;

    public function __construct(
        private ConnectionInterface $database,
        private PropertyTypeRegistry $propertyTypes,
        private ActorOperationAuthorizer $authorizer,
        object $securityEvents,
        private ?QueryScopeProvider $queryScopeProvider = null,
        private ?string $recordListCursorKey = null,
        // Applies relation delete policies on purge; without it any incoming edge refuses.
        private ?DatabaseRecordRelations $relations = null,
        // Keeps each storage's витрина row in the write's transaction; without it no витрина is written.
        private ?StorageViewSync $views = null,
        // Times reads and writes for larena/monitoring when it is installed; a no-op otherwise.
        private StorageMetrics $metrics = new StorageMetrics(),
        // Seals the encrypted fields of a write (larena-specs docs/architecture/2026-10-22-storage-field-encryption.md);
        // without it a write to a schema with an encrypted field is refused (storage_field_encryption_unavailable).
        private ?StorageFieldSealer $sealer = null,
        // The site's data rules (larena/licensing) asked before every record write, whoever writes: the admin, REST,
        // commands, SitePack, solutions and jobs all come through here. Without it every write goes as before.
        private ?StorageDataWrites $dataWrites = null,
        // Whether the record takes a write at all (RecordWriteRules: an archived space, an archived record), asked in the
        // transaction of every record write, whoever writes. Without it every write goes as before.
        private RecordWriteRules $rules = new RecordWriteRules(),
        // The schemas a person reaches through another server's short token (T-039): only those their packages opened.
        // Without one given, none is open to such a token; anyone else is asked as before.
        private ShortTokenSchemas $shortTokenSchemas = new ShortTokenSchemas(),
        // The host's check of the page documents a write keeps (Closure(): ?CompositionWriteCheck: a block bound to a
        // data source its writer may not choose is not kept), asked in the transaction of every version written,
        // whoever writes. Without it every write goes as before.
        private ?Closure $compositionWrites = null,
        /**
         * The names of one scope (core's ScopeRefResolver): a site has its own, `site:<key>`, and its data scope, and a
         * record's `scope_ref` may keep either. Without it a scope has the one name it is asked by.
         *
         * @var (Closure(string): list<string>)|null
         */
        private ?Closure $scopeNames = null,
    ) {
        $this->normalizer = new SchemaDefinitionNormalizer($propertyTypes);
        $this->targetsTaken = new ArrayObject();
        $this->securityEvents = $securityEvents instanceof StorageSecurityEventSink
            ? $securityEvents
            : AuditStorageSecurityEventSink::fromObject($securityEvents);
        $this->converter = new StorageRecordConverter($database, $propertyTypes);
    }

    /** The same storage, whose rights are asked once for the person of $rights. */
    public function askedOnce(RightsAskedOnce $rights, ShortTokenSchemas $schemas): self
    {
        return new self($this->database, $this->propertyTypes, $rights->authorizer('records', $this->authorizer), $this->securityEvents, $this->queryScopeProvider,
            $this->recordListCursorKey, $this->relations, $this->views, $this->metrics, $this->sealer, $this->dataWrites, $this->rules, $schemas,
            $this->compositionWrites, $this->scopeNames);
    }

    public function connection(): ConnectionInterface
    {
        return $this->database;
    }

    public function registerSchemaVersion(
        array $definition,
        ?int $expectedHeadVersion,
        string $actor,
        ?string $correlationId = null,
    ): StorageSchemaVersion {
        $this->assertActor($actor);
        $this->authorizer->assertAllowed(
            $actor,
            $expectedHeadVersion === null ? 'storage.schema.create' : 'storage.schema.version',
        );
        if ($expectedHeadVersion !== null) {
            $safeCorrelationId = $this->correlationId($correlationId, 'storage-schema');
            $safeSchemaId = $this->safeSchemaId($definition);
            try {
                $this->emit(
                    'storage.schema.version_rejected',
                    $actor,
                    'storage-schema:' . $safeSchemaId,
                    $safeCorrelationId,
                    [
                        'schema_id' => $safeSchemaId,
                        'expected_head_version' => $expectedHeadVersion,
                        'reason_code' => 'storage_schema_version_requires_migration_plan',
                    ],
                );
            } catch (Throwable $exception) {
                throw StoragePersistenceFailed::from($exception);
            }
            throw new StorageRejected('storage_schema_version_requires_migration_plan');
        }
        $normalized = $this->normalizer->normalize($definition);
        $schemaId = $normalized['schema_id'];
        $ownerPackage = $normalized['owner_package'];
        $reasonRequired = ($normalized['reason_required'] ?? false) === true;
        $fields = $normalized['fields'];
        $definitionJson = $this->canonicalJson($normalized);
        $definitionHash = hash('sha256', $definitionJson);
        $correlationId = $this->correlationId($correlationId, 'storage-schema');

        try {
            return StorageTransaction::write($this->database, function () use (
                $schemaId,
                $ownerPackage,
                $fields,
                $definitionJson,
                $definitionHash,
                $actor,
                $correlationId,
                $reasonRequired,
                $normalized,
            ): StorageSchemaVersion {
                $now = $this->timestamp();
                if ($this->database->table('larena_storage_schemas')->where('schema_id', $schemaId)->exists()) {
                    throw new StorageConflict('storage_schema_already_exists');
                }
                RecordWriteRules::assertSchemaTargets($this->database, $schemaId, $ownerPackage, $fields);
                $version = 1;
                $this->database->table('larena_storage_schemas')->insert([
                    'schema_id' => $schemaId,
                    'current_version' => $version,
                    'current_hash' => $definitionHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->database->table('larena_storage_schema_versions')->insert([
                    'schema_id' => $schemaId,
                    'version' => $version,
                    'definition' => $definitionJson,
                    'definition_hash' => $definitionHash,
                    'owner_package' => $ownerPackage,
                    'created_by' => $actor,
                    'correlation_id' => $correlationId,
                    'created_at' => $now,
                ]);

                $schema = new StorageSchemaVersion(
                    new StorageSchemaVersionRef($schemaId, $version),
                    $ownerPackage,
                    $fields,
                    $definitionHash,
                    $actor,
                    $correlationId,
                    $now,
                    $reasonRequired,
                    StorageSchemaVersion::rulesOf($normalized),
                );
                $this->emit('storage.schema.created', $actor, 'storage-schema:' . $schema->ref->key(), $correlationId, [
                    'schema_id' => $schemaId,
                    'schema_version' => $version,
                    'owner_package' => $ownerPackage,
                    'field_count' => count($fields),
                ]);

                return $schema;
            });
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isConstraint($exception)) {
                throw new StorageConflict('storage_schema_version_conflict');
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    public function create(
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->metrics->timeWrite(
            'create',
            fn (): StorageWriteResult => $this->createVersion($ownerRef, $schema, $values, $actor, $correlationId, $reason),
        );
    }

    public function compareAndSwap(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->metrics->timeWrite(
            'update',
            fn (): StorageWriteResult => $this->compareAndSwapVersion($ownerRef, $expected, $schema, $values, $actor, $correlationId, $reason),
        );
    }

    public function transition(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $operation,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->metrics->timeWrite(
            $operation === 'delete' ? 'archive' : $operation,
            fn (): StorageWriteResult => $this->transitionVersion($ownerRef, $expected, $schema, $values, $operation, $actor, $correlationId, $reason),
        );
    }

    public function switchPrimary(
        StorageSchemaVersionRef $schema,
        string $flagField,
        ?StorageRecordVersionRef $from,
        StorageRecordVersionRef $to,
        string $actor,
        ?string $groupField = null,
        ?string $correlationId = null,
        ?string $reason = null,
    ): array {
        return $this->metrics->timeWrite(
            'update',
            fn (): array => $this->switchPrimaryVersions($schema, $flagField, $from, $to, $actor, $groupField, $correlationId, $reason),
        );
    }

    public function importRecord(
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        ?string $recordId,
        #[\SensitiveParameter] array $versions,
        bool $archived,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        return $this->metrics->timeWrite(
            'create',
            fn (): StorageWriteResult => $this->importVersions($ownerRef, $schema, $recordId, $versions, $archived, $actor, $correlationId, $reason),
        );
    }

    public function purge(array $current, string $actor, ?string $correlationId = null): int
    {
        return $this->metrics->timeWrite('purge', fn (): int => $this->purgeVersions($current, $actor, $correlationId));
    }

    /**
     * The rights a read or a write of a storage's records asks, asked beforehand.
     *
     * @param 'read'|'create'|'update'|'archive' $operation
     * @throws StorageRejected|AccessMutationRejected
     */
    public function assertMayWork(string $actor, string $schemaId, string $operation): void
    {
        [$right, $action] = match ($operation) {
            'read' => ['storage.record.read', PackageSchemaRights::READ],
            'create' => ['storage.record.create', PackageSchemaRights::CREATE],
            'update' => ['storage.record.update', PackageSchemaRights::CHANGE],
            'archive' => ['storage.record.delete', PackageSchemaRights::ARCHIVE],
        };
        $this->authorizer->assertAllowed($actor, $right);
        $this->shortTokenSchemas->assertReachable($actor, $schemaId, $action);
    }

    /**
     * The question every read and write here asks, for a caller that looks a record up by itself before it comes here.
     *
     * @param PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE $action
     * @throws StorageRejected|\Larena\Access\Exceptions\AccessMutationRejected as {@see ShortTokenSchemas::assertReachable()}
     */
    public function assertReachable(string $actor, string $schemaId, string $action = PackageSchemaRights::READ): void
    {
        $this->shortTokenSchemas->assertReachable($actor, $schemaId, $action);
    }

    public function readAdminVersion(
        StorageRecordVersionRef $ref,
        string $actor,
        bool $forUpdate = false,
    ): StorageRecordVersion {
        return $this->metrics->timeRead(fn (): StorageRecordVersion => $this->readVersion($ref, $actor, $forUpdate));
    }

    /**
     * The current versions of several records of one schema, read together: what {@see readAdminVersion()} answers
     * for each record's current revision, with its right asked once and one query for all of them. Every version is
     * verified as a single read verifies it (its values against their hash, the hash and the schema version against
     * the record's head); a record that is not there, or that fails this, is left out, as its own read would refuse it.
     *
     * @param list<string> $recordIds at most {@see self::MAX_BATCH_READ}
     * @return array<string, StorageRecordVersion> by record id
     */
    public function readAdminCurrentVersions(string $schemaId, array $recordIds, string $actor): array
    {
        $this->assertSchemaId($schemaId);
        $this->assertActor($actor);
        $this->authorizer->assertAllowed($actor, 'storage.record.read');
        $this->shortTokenSchemas->assertReachable($actor, $schemaId);
        $recordIds = array_values(array_unique($recordIds));
        if (count($recordIds) > self::MAX_BATCH_READ) {
            throw new StorageRejected('storage_record_batch_read_limit_exceeded');
        }
        if ($recordIds === []) {
            return [];
        }

        return $this->metrics->timeRead(function () use ($schemaId, $recordIds): array {
            try {
                $rows = $this->database->table('larena_storage_records as heads')
                    ->join('larena_storage_record_versions as versions', static function ($join): void {
                        $join->on('versions.schema_id', '=', 'heads.schema_id')
                            ->on('versions.record_id', '=', 'heads.record_id')
                            ->on('versions.revision', '=', 'heads.current_revision');
                    })
                    ->where('heads.schema_id', $schemaId)
                    ->whereIn('heads.record_id', $recordIds)
                    ->select([
                        'versions.schema_id', 'versions.record_id', 'versions.revision', 'versions.owner_ref',
                        'versions.schema_version', 'versions.values_json', 'versions.content_hash',
                        'versions.operation', 'versions.created_by', 'versions.correlation_id', 'versions.created_at',
                        'heads.current_hash as head_hash', 'heads.current_schema_version as head_schema_version',
                    ])
                    ->get();
            } catch (Throwable $exception) {
                throw StoragePersistenceFailed::from($exception);
            }
            $versions = [];
            foreach ($rows as $row) {
                try {
                    $version = $this->hydrateRecordVersion($row);
                } catch (StorageRejected) {
                    continue;
                }
                if (hash_equals($version->contentHash, (string) $row->head_hash)
                    && $version->schema->version === (int) $row->head_schema_version) {
                    $versions[$version->ref->recordId] = $version;
                }
            }

            return $versions;
        });
    }

    public function readAdminCurrentVersion(
        string $schemaId,
        string $ownerRef,
        string $actor,
        bool $forUpdate = false,
    ): ?StorageRecordVersion {
        return $this->metrics->timeRead(
            fn (): ?StorageRecordVersion => $this->readCurrentVersion($schemaId, $ownerRef, $actor, $forUpdate),
        );
    }

    private function createVersion(
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        $this->assertOwnerRef($ownerRef);
        $this->assertActor($actor);
        $reason = $this->changeReason($reason);
        $this->authorizer->assertAllowed($actor, 'storage.record.create');
        $this->shortTokenSchemas->assertReachable($actor, $schema->schemaId, PackageSchemaRights::CREATE);
        $this->assertDataWrite($schema, $values, StorageDataWrites::CREATE);
        $correlationId = $this->correlationId($correlationId, 'storage-record');

        try {
            return StorageTransaction::write($this->database, function () use ($ownerRef, $schema, $values, $actor, $correlationId, $reason): StorageWriteResult {
                $this->rules->assertWritable($schema->schemaId);
                // A shared lock: writers to one storage run side by side, while a schema
                // apply (which takes the row for update) waits for them and they for it.
                $schemaHead = $this->database->table('larena_storage_schemas')
                    ->where('schema_id', $schema->schemaId)
                    ->sharedLock()
                    ->first();
                $schemaVersion = $this->loadSchemaVersion($schema, 'shared');
                if (!$schemaHead instanceof stdClass
                    || (int) $schemaHead->current_version !== $schema->version
                    || !hash_equals((string) $schemaHead->current_hash, $schemaVersion->definitionHash)) {
                    throw new StorageRejected('storage_record_schema_not_current');
                }
                // The id comes first: an encrypted value is bound to its record.
                $recordId = 'record-' . bin2hex(random_bytes(16));
                $normalizedValues = $this->storedValues($schemaVersion, $recordId, $values, [], RecordWriteRules::mustHold($schemaVersion, null));
                // The schema's rules over the values: its references, its keys (RecordWriteRules).
                if (RecordWriteRules::governs($schemaVersion)) {
                    // Whether the writer may read the targets first: a target it may not read is refused before anything
                    // about the target is looked at, as one that is not there.
                    $this->assertReferencesReachable($schemaVersion, $actor, null, $normalizedValues);
                    $this->rules->assertReferences($this->database, $schemaVersion, null, $normalizedValues, 'create');
                    $this->rules->writeKeys($this->database, $schemaVersion, $recordId, null, RecordWriteRules::keysOf($schemaVersion, $normalizedValues, false));
                }
                $normalizedValues = $this->keptCompositions($schemaVersion, $actor, [], $normalizedValues);
                $valuesJson = $this->canonicalJson($normalizedValues);
                $contentHash = hash('sha256', $valuesJson);
                $now = $this->timestamp();

                $this->database->table('larena_storage_records')->insert([
                    'record_id' => $recordId,
                    'schema_id' => $schema->schemaId,
                    'owner_ref' => $ownerRef,
                    'current_revision' => 1,
                    'current_schema_version' => $schema->version,
                    'current_hash' => $contentHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->insertRecordVersion(
                    $schema,
                    $recordId,
                    1,
                    $ownerRef,
                    $valuesJson,
                    $contentHash,
                    'create',
                    $actor,
                    $correlationId,
                    $now,
                );
                $this->views?->recordWritten($schemaVersion, $recordId, 1, $this->viewValues($schemaVersion, $normalizedValues), $contentHash, $now, $now);

                $record = new StorageRecordVersion(
                    new StorageRecordVersionRef($schema->schemaId, $recordId, 1),
                    $ownerRef,
                    $schema,
                    $normalizedValues,
                    $contentHash,
                    'create',
                    $actor,
                    $correlationId,
                    $now,
                );
                $this->emitRecord('storage.record.created', $record, $actor, $correlationId, $reason);

                return new StorageWriteResult($record);
            });
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isConstraint($exception)) {
                throw new StorageConflict('storage_record_owner_conflict');
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /** @param array<array-key, mixed> $versions */
    private function importVersions(
        string $ownerRef,
        StorageSchemaVersionRef $schema,
        ?string $givenRecordId,
        #[\SensitiveParameter] array $versions,
        bool $archived,
        string $actor,
        ?string $correlationId,
        ?string $reason,
    ): StorageWriteResult {
        $this->assertOwnerRef($ownerRef);
        $this->assertActor($actor);
        $recordId = $givenRecordId ?? 'record-' . bin2hex(random_bytes(16));
        if (preg_match('/\Arecord-[a-f0-9]{32}\z/D', $recordId) !== 1 || $versions === [] || !array_is_list($versions)
            || count($versions) > self::HISTORY_KEEP_LIMIT) {
            throw new StorageRejected('storage_record_import_invalid');
        }
        foreach ($versions as $values) {
            if (!is_array($values)) {
                throw new StorageRejected('storage_record_import_invalid');
            }
        }
        $reason = $this->changeReason($reason);
        $this->assertReasonGiven($schema, $reason);
        $this->authorizer->assertAllowed($actor, 'storage.record.create');
        $this->shortTokenSchemas->assertReachable($actor, $schema->schemaId, PackageSchemaRights::CREATE);
        /** @var array<string, mixed> $lastValues */
        $lastValues = $versions[count($versions) - 1];
        $this->assertDataWrite($schema, $lastValues, StorageDataWrites::CREATE);
        $correlationId = $this->correlationId($correlationId, 'storage-record');

        try {
            return StorageTransaction::write($this->database, function () use ($ownerRef, $schema, $givenRecordId, $recordId, $versions, $archived, $actor, $correlationId, $reason): StorageWriteResult {
                $this->rules->assertWritable($schema->schemaId, ...($givenRecordId === null ? [] : [$givenRecordId]));
                $schemaHead = $this->database->table('larena_storage_schemas')
                    ->where('schema_id', $schema->schemaId)
                    ->sharedLock()
                    ->first();
                $schemaVersion = $this->loadSchemaVersion($schema, 'shared');
                if (!$schemaHead instanceof stdClass
                    || (int) $schemaHead->current_version !== $schema->version
                    || !hash_equals((string) $schemaHead->current_hash, $schemaVersion->definitionHash)) {
                    throw new StorageRejected('storage_record_schema_not_current');
                }
                // The owner ref is the record's key in its schema (a source's own id, as `client:cli_…`): the same
                // import again finds its record and writes nothing; another record under that key is a conflict.
                $taken = $this->database->table('larena_storage_records')
                    ->where('schema_id', $schema->schemaId)
                    ->where('owner_ref', $ownerRef)
                    ->lockForUpdate()
                    ->first();
                if ($taken instanceof stdClass) {
                    return new StorageWriteResult($this->importedAlready($taken, $schemaVersion, $givenRecordId, $versions, $archived));
                }
                if ($this->database->table('larena_storage_records')->where('record_id', $recordId)->exists()) {
                    throw new StorageConflict('storage_record_import_id_taken');
                }
                $now = $this->timestamp();
                $last = count($versions);
                $normalizedValues = [];
                $contentHash = '';
                $operation = 'create';
                foreach ($versions as $index => $values) {
                    /** @var array<string, mixed> $values */
                    // An unchanged encrypted value keeps the envelope of the version before.
                    $before = $normalizedValues;
                    // What the record is now holds its `required_on_create` values, unless a package transfers its own
                    // records (RecordWriteRules::transfers()); an earlier version is history and may have none.
                    $mustHold = $index + 1 === $last && !$this->rules->transfers($schemaVersion) ? RecordWriteRules::mustHold($schemaVersion, null) : [];
                    $normalizedValues = $this->storedValues($schemaVersion, $recordId, $values, $before, $mustHold);
                    // Its page documents are the importer's, as a write's are (CompositionWriteCheck, in the host's form
                    // first): each version is asked about what it changes from the version before, the first about all.
                    $normalizedValues = $this->keptCompositions($schemaVersion, $actor, $before, $normalizedValues);
                    $valuesJson = $this->canonicalJson($normalizedValues);
                    $contentHash = hash('sha256', $valuesJson);
                    $revision = $index + 1;
                    $operation = $revision === 1 ? 'create' : 'update';
                    if ($revision === $last && $archived && $revision > 1) {
                        $operation = 'delete';
                    }
                    if ($revision === 1) {
                        $this->database->table('larena_storage_records')->insert([
                            'record_id' => $recordId,
                            'schema_id' => $schema->schemaId,
                            'owner_ref' => $ownerRef,
                            'current_revision' => $last,
                            'current_schema_version' => $schema->version,
                            'current_hash' => '',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                    $this->insertRecordVersion($schema, $recordId, $revision, $ownerRef, $valuesJson, $contentHash, $operation, $actor, $correlationId, $now);
                }
                $this->database->table('larena_storage_records')
                    ->where('record_id', $recordId)
                    ->where('schema_id', $schema->schemaId)
                    ->update(['current_hash' => $contentHash]);
                // The keys of what the record is now; its references are the importer's to map (RecordWriteRules).
                $this->rules->writeKeys($this->database, $schemaVersion, $recordId, null, RecordWriteRules::keysOf($schemaVersion, $normalizedValues, $operation === RecordWriteRules::ARCHIVING_OPERATION));
                // The record is in its schema's lists at once, as a written one is (a SitePack import still rebuilds).
                $this->views?->recordWritten($schemaVersion, $recordId, $last, $this->viewValues($schemaVersion, $normalizedValues), $contentHash, $now, $now);

                $record = new StorageRecordVersion(
                    new StorageRecordVersionRef($schema->schemaId, $recordId, $last),
                    $ownerRef,
                    $schema,
                    $normalizedValues,
                    $contentHash,
                    $operation,
                    $actor,
                    $correlationId,
                    $now,
                );
                $payload = [
                    'schema_id' => $schema->schemaId,
                    'schema_version' => $schema->version,
                    'record_id' => $recordId,
                    'record_revision' => $last,
                    'operation' => $operation,
                    'field_count' => count($normalizedValues),
                    'owner_ref' => $ownerRef,
                    'archived' => $operation === 'delete',
                ];
                if ($reason !== null) {
                    $payload['reason'] = $reason;
                }
                $this->emit('storage.record.imported', $actor, 'storage-record:' . $recordId, $correlationId, $payload);

                return new StorageWriteResult($record);
            });
        } catch (StorageRejected|StorageConflict $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isConstraint($exception)) {
                throw new StorageConflict('storage_record_import_id_taken');
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * The record an import under a taken owner ref names: the same import again (its id when one was given, as many
     * revisions, the last one's values and archive state as stored) is the record as it is; anything else is
     * StorageConflict storage_record_import_owner_taken.
     *
     * @param list<mixed> $versions
     */
    private function importedAlready(stdClass $head, StorageSchemaVersion $schema, ?string $givenRecordId, #[\SensitiveParameter] array $versions, bool $archived): StorageRecordVersion
    {
        $recordId = (string) $head->record_id;
        $count = count($versions);
        $current = $this->recordVersionInternal(new StorageRecordVersionRef($schema->ref->schemaId, $recordId, (int) $head->current_revision));
        $expectedOperation = $count === 1 ? 'create' : ($archived ? 'delete' : 'update');
        if (($givenRecordId !== null && $givenRecordId !== $recordId)
            || $current->ref->revision !== $count
            || $current->schema->version !== $schema->ref->version
            || $current->operation !== $expectedOperation) {
            throw new StorageConflict('storage_record_import_owner_taken');
        }
        /** @var array<string, mixed> $lastValues */
        $lastValues = $versions[$count - 1];
        $stored = $this->storedValues($schema, $recordId, $lastValues, $current->values);
        // A version written before an empty value was no value may keep one (`""`, `null`): the same pack again leaves
        // it out now, and is still the same import (SchemaDefinitionNormalizer::isEmptyValue()).
        if (!hash_equals($current->contentHash, hash('sha256', $this->canonicalJson($stored)))
            && $this->canonicalJson(SchemaDefinitionNormalizer::withoutEmptyValues($current->values)) !== $this->canonicalJson($stored)) {
            throw new StorageConflict('storage_record_import_owner_taken');
        }

        return $current;
    }

    private function compareAndSwapVersion(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        $this->assertOwnerRef($ownerRef);
        $this->assertActor($actor);
        $reason = $this->changeReason($reason);
        $this->assertReasonGiven($schema, $reason);
        $this->authorizer->assertAllowed($actor, 'storage.record.update');
        $this->shortTokenSchemas->assertReachable($actor, $schema->schemaId, PackageSchemaRights::CHANGE);
        $this->assertDataWrite($schema, $values, StorageDataWrites::EDIT);

        return $this->writeNextVersion(
            ownerRef: $ownerRef,
            expected: $expected,
            schema: $schema,
            values: $values,
            actor: $actor,
            correlationId: $this->correlationId($correlationId, 'storage-record'),
            operation: 'update',
            reason: $reason,
        );
    }

    private function transitionVersion(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $operation,
        string $actor,
        ?string $correlationId = null,
        ?string $reason = null,
    ): StorageWriteResult {
        if (!in_array($operation, ['delete', 'restore'], true)) {
            throw new InvalidArgumentException('storage_record_transition_invalid');
        }
        $this->assertOwnerRef($ownerRef);
        $this->assertActor($actor);
        $reason = $this->changeReason($reason);
        $this->assertReasonGiven($schema, $reason);
        $this->authorizer->assertAllowed($actor, 'storage.record.' . $operation);
        $this->shortTokenSchemas->assertReachable($actor, $schema->schemaId, PackageSchemaRights::ARCHIVE);
        // Restoring is a change of the record; archiving is not asked: it brings the site back within the limit.
        if ($operation === 'restore') {
            $this->assertDataWrite($schema, $values, StorageDataWrites::EDIT);
        }

        return $this->writeNextVersion(
            ownerRef: $ownerRef,
            expected: $expected,
            schema: $schema,
            values: $values,
            actor: $actor,
            correlationId: $this->correlationId($correlationId, 'storage-record'),
            operation: $operation,
            reason: $reason,
        );
    }

    public function pruneHistory(string $schemaId, array $recordIds, int $keep, string $actor, ?string $correlationId = null): int
    {
        $this->assertActor($actor);
        if ($keep < 1 || $keep > self::HISTORY_KEEP_LIMIT || $recordIds === [] || in_array('', $recordIds, true)
            || count($recordIds) > self::PURGE_LIMIT || count(array_unique($recordIds)) !== count($recordIds)) {
            throw new StorageRejected('storage_record_history_prune_invalid');
        }
        $this->authorizer->assertAllowed($actor, 'storage.record.update');
        $this->shortTokenSchemas->assertReachable($actor, $schemaId, PackageSchemaRights::CHANGE);
        $correlationId = $this->correlationId($correlationId, 'storage-record');
        sort($recordIds, SORT_STRING);

        try {
            return StorageTransaction::write($this->database, function () use ($schemaId, $recordIds, $keep, $actor, $correlationId): int {
                $this->rules->assertWritable($schemaId, ...$recordIds);
                $removed = 0;
                $records = 0;
                $localizedPruned = [];
                foreach (array_chunk($recordIds, self::PURGE_CHUNK) as $chunk) {
                    $heads = [];
                    foreach ($this->database->table('larena_storage_records')
                        ->where('schema_id', $schemaId)
                        ->whereIn('record_id', $chunk)
                        ->lockForUpdate()
                        ->get(['record_id', 'current_revision']) as $row) {
                        $heads[(string) $row->record_id] = (int) $row->current_revision;
                    }
                    // A revision a publication names (its head, the one before, a scheduled one) stays readable.
                    $kept = [];
                    if ($this->tableExists('larena_storage_publication_states')) {
                        foreach ($this->database->table('larena_storage_publication_states')
                            ->where('schema_id', $schemaId)->whereIn('record_id', $chunk)
                            ->get(['record_id', 'published_revision', 'previous_published_revision']) as $row) {
                            foreach ([$row->published_revision, $row->previous_published_revision] as $revision) {
                                if ($revision !== null) {
                                    $kept[(string) $row->record_id][] = (int) $revision;
                                }
                            }
                        }
                    }
                    if ($this->tableExists('larena_storage_publication_log')) {
                        foreach ($this->database->table('larena_storage_publication_log')
                            ->where('schema_id', $schemaId)->whereIn('record_id', $chunk)->whereNotNull('revision')
                            ->get(['record_id', 'revision']) as $row) {
                            $kept[(string) $row->record_id][] = (int) $row->revision;
                        }
                    }
                    foreach ($heads as $recordId => $current) {
                        $below = $current - $keep;
                        if ($below < 1) {
                            continue;
                        }
                        $deleted = $this->database->table('larena_storage_record_versions')
                            ->where('schema_id', $schemaId)->where('record_id', $recordId)
                            ->where('revision', '<=', $below)
                            ->whereNotIn('revision', $kept[$recordId] ?? [])
                            ->delete();
                        if ($deleted > 0 && $this->tableExists('larena_storage_localized_values')
                            && $this->database->table('larena_storage_localized_values')
                                ->where('schema_id', $schemaId)->where('record_id', $recordId)
                                ->where('revision', '<=', $below)
                                ->whereNotIn('revision', $kept[$recordId] ?? [])
                                ->delete() > 0) {
                            $localizedPruned[] = (string) $recordId;
                        }
                        $removed += $deleted;
                        $records += $deleted > 0 ? 1 : 0;
                    }
                }
                if ($localizedPruned !== []) {
                    // A published entry's projection version counts the record's localized values
                    // of every revision: the site витрина rewrites the rows, or stops answering for them.
                    if ($this->views !== null) {
                        $this->views->localizedValuesPruned($schemaId, $localizedPruned);
                    } else {
                        (new PublishedSiteViewRegistry($this->database, 0.0))->silenceRecords($schemaId, $localizedPruned);
                    }
                }
                if ($removed > 0) {
                    $this->emit('storage.record.history_pruned', $actor, 'storage-schema:' . $schemaId, $correlationId, [
                        'schema_id' => $schemaId,
                        'records' => $records,
                        'versions_removed' => $removed,
                        'keep' => $keep,
                        'operation' => 'prune',
                    ]);
                }

                return $removed;
            });
        } catch (StorageRejected|StorageConflict $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isBusy($exception)) {
                throw new StorageConflict('storage_record_revision_conflict', $exception);
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    public function historyPruneCount(string $schemaId, int $keep): array
    {
        if ($keep < 1 || $keep > self::HISTORY_KEEP_LIMIT || $schemaId === '') {
            throw new StorageRejected('storage_record_history_prune_invalid');
        }
        try {
            // The same rule as pruneHistory(): below each record's newest $keep, and no publication names the revision.
            $query = $this->database->table('larena_storage_record_versions as v')
                ->join('larena_storage_records as r', static function ($join): void {
                    $join->on('r.schema_id', '=', 'v.schema_id')->on('r.record_id', '=', 'v.record_id');
                })
                ->where('v.schema_id', $schemaId);
            $grammar = $query->getGrammar();
            $query->whereRaw($grammar->wrap('v.revision').' <= '.$grammar->wrap('r.current_revision').' - ?', [$keep]);
            if ($this->tableExists('larena_storage_publication_states')) {
                $query->whereNotExists(static function ($sub): void {
                    $sub->selectRaw('1')->from('larena_storage_publication_states as p')
                        ->whereColumn('p.schema_id', 'v.schema_id')->whereColumn('p.record_id', 'v.record_id')
                        ->where(static function ($either): void {
                            $either->whereColumn('p.published_revision', 'v.revision')->orWhereColumn('p.previous_published_revision', 'v.revision');
                        });
                });
            }
            if ($this->tableExists('larena_storage_publication_log')) {
                $query->whereNotExists(static function ($sub): void {
                    $sub->selectRaw('1')->from('larena_storage_publication_log as l')
                        ->whereColumn('l.schema_id', 'v.schema_id')->whereColumn('l.record_id', 'v.record_id')
                        ->whereColumn('l.revision', 'v.revision');
                });
            }
            $row = $query->selectRaw('count(*) as versions, count(distinct '.$grammar->wrap('v.record_id').') as records')->first();
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }

        return ['versions' => (int) ($row->versions ?? 0), 'records' => (int) ($row->records ?? 0)];
    }

    private function purgeVersions(array $current, string $actor, ?string $correlationId = null): int
    {
        $this->assertActor($actor);
        if ($current === [] || !array_is_list($current) || count($current) > self::PURGE_LIMIT) {
            throw new StorageRejected('storage_record_purge_invalid');
        }
        $schemaId = null;
        $expected = [];
        foreach ($current as $ref) {
            if (!$ref instanceof StorageRecordVersionRef || isset($expected[$ref->recordId])
                || ($schemaId !== null && $ref->schemaId !== $schemaId)) {
                throw new StorageRejected('storage_record_purge_invalid');
            }
            $schemaId = $ref->schemaId;
            $expected[$ref->recordId] = $ref->revision;
        }
        $this->authorizer->assertAllowed($actor, 'storage.record.purge');
        $this->shortTokenSchemas->assertReachable($actor, (string) $schemaId, PackageSchemaRights::ARCHIVE);
        $correlationId = $this->correlationId($correlationId, 'storage-record');
        $recordIds = array_map('strval', array_keys($expected));
        sort($recordIds, SORT_STRING);

        try {
            return StorageTransaction::write($this->database, function () use ($schemaId, $expected, $recordIds, $actor, $correlationId): int {
                $this->rules->assertWritable((string) $schemaId, ...$recordIds);
                // A record a package schema's reference names stays (owner decision on record@1, 2026-10-04).
                if (RecordWriteRules::referencedFromSchemas($this->database, (string) $schemaId, $recordIds)) {
                    throw new StorageRejected('storage_record_purge_referenced');
                }
                $heads = [];
                foreach (array_chunk($recordIds, self::PURGE_CHUNK) as $chunk) {
                    foreach ($this->database->table('larena_storage_records')
                        ->where('schema_id', $schemaId)
                        ->whereIn('record_id', $chunk)
                        ->lockForUpdate()
                        ->get(['record_id', 'current_revision']) as $row) {
                        $heads[(string) $row->record_id] = (int) $row->current_revision;
                    }
                }
                foreach ($expected as $recordId => $revision) {
                    if (!array_key_exists($recordId, $heads)) {
                        throw new StorageRejected('storage_record_unknown');
                    }
                    if ($heads[$recordId] !== $revision) {
                        throw new StorageConflict('storage_record_revision_conflict');
                    }
                }

                if ($this->relations !== null && $this->tableExists('larena_storage_record_relations')) {
                    // Each relation reaching in from outside follows its declared
                    // delete policy; restrict still refuses the whole purge.
                    try {
                        $this->relations->releaseIncomingEdges($recordIds, $actor, $correlationId);
                    } catch (RelationRejected) {
                        throw new StorageRejected('storage_record_purge_referenced');
                    }
                } elseif ($this->tableExists('larena_storage_record_relations')) {
                    foreach (array_chunk($recordIds, self::PURGE_CHUNK) as $chunk) {
                        $external = $this->database->table('larena_storage_record_relations')
                            ->whereIn('to_record_id', $chunk)
                            ->whereNotIn('from_record_id', $recordIds)
                            ->exists();
                        if ($external) {
                            throw new StorageRejected('storage_record_purge_referenced');
                        }
                    }
                }

                $versions = 0;
                foreach (array_chunk($recordIds, self::PURGE_CHUNK) as $chunk) {
          if ($this->tableExists('larena_storage_record_relations')) {
                        $this->database->table('larena_storage_record_relations')
                            ->where(static function ($query) use ($chunk): void {
                                $query->whereIn('from_record_id', $chunk)->orWhereIn('to_record_id', $chunk);
                            })
                            ->delete();
                    }
                    foreach ([
                        'larena_storage_localized_values',
                        'larena_storage_publication_states',
                        'larena_storage_publication_log',
                        'larena_storage_published_keys',
                    ] as $table) {
            if ($this->tableExists($table)) {
                            $this->database->table($table)
                                ->where('schema_id', $schemaId)
                                ->whereIn('record_id', $chunk)
                                ->delete();
                        }
                    }
                    // The records leave every slot of the storage's site витрина, whatever wrote it.
                    (new PublishedSiteViewRegistry($this->database, 0.0))->deleteRecords((string) $schemaId, $chunk);
                    // And give up their keys (RecordWriteRules).
                    RecordWriteRules::forgetKeys($this->database, (string) $schemaId, $chunk);
                    $versions += $this->database->table('larena_storage_record_versions')
                        ->where('schema_id', $schemaId)
                        ->whereIn('record_id', $chunk)
                        ->delete();
                    $this->database->table('larena_storage_records')
                        ->where('schema_id', $schemaId)
                        ->whereIn('record_id', $chunk)
                        ->delete();
                }
                $this->views?->recordsRemoved((string) $schemaId, $recordIds);

                foreach ($recordIds as $recordId) {
                    $this->emit('storage.record.purged', $actor, 'storage-record:' . $recordId, $correlationId, [
                        'schema_id' => $schemaId,
                        'record_id' => $recordId,
                        'record_revision' => $expected[$recordId],
                        'operation' => 'purge',
                    ]);
                }

                return $versions;
            });
        } catch (StorageRejected|StorageConflict $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isBusy($exception)) {
                throw new StorageConflict('storage_record_revision_conflict', $exception);
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    public function schemaVersion(
        StorageSchemaVersionRef $ref,
        bool $forUpdate = false,
    ): StorageSchemaVersion
    {
        return $this->loadSchemaVersion($ref, $forUpdate ? 'update' : null);
    }

    /** @param 'update'|'shared'|null $lock */
    private function loadSchemaVersion(StorageSchemaVersionRef $ref, ?string $lock): StorageSchemaVersion
    {
        try {
            $query = $this->database->table('larena_storage_schema_versions')
                ->where('schema_id', $ref->schemaId)
                ->where('version', $ref->version);
            if ($lock === 'update') {
                $query->lockForUpdate();
            } elseif ($lock === 'shared') {
                $query->sharedLock();
            }
            $row = $query->first();
            if (!$row instanceof stdClass) {
                throw new StorageRejected('storage_schema_version_unknown');
            }

            return $this->hydrateSchemaVersion($row);
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    private function readVersion(
        StorageRecordVersionRef $ref,
        string $actor,
        bool $forUpdate = false,
    ): StorageRecordVersion {
        $this->assertActor($actor);
        $this->authorizer->assertAllowed($actor, 'storage.record.read');
        $this->shortTokenSchemas->assertReachable($actor, $ref->schemaId);

        return $this->recordVersionInternal($ref, $forUpdate);
    }

    private function readCurrentVersion(
        string $schemaId,
        string $ownerRef,
        string $actor,
        bool $forUpdate = false,
    ): ?StorageRecordVersion {
        $this->assertSchemaId($schemaId);
        $this->assertOwnerRef($ownerRef);
        $this->assertActor($actor);
        $this->authorizer->assertAllowed($actor, 'storage.record.read');
        $this->shortTokenSchemas->assertReachable($actor, $schemaId);

        try {
            $headQuery = $this->database->table('larena_storage_records')
                ->where('schema_id', $schemaId)
                ->where('owner_ref', $ownerRef);
            if ($forUpdate) {
                $headQuery->lockForUpdate();
            }
            $head = $headQuery->first();
            if (!$head instanceof stdClass) {
                return null;
            }

            $record = $this->recordVersionInternal(
                new StorageRecordVersionRef(
                    $schemaId,
                    (string) $head->record_id,
                    (int) $head->current_revision,
                ),
                $forUpdate,
            );
            if ($record->ownerRef !== $ownerRef
                || $record->schema->version !== (int) $head->current_schema_version
                || !hash_equals($record->contentHash, (string) $head->current_hash)) {
                throw new StorageRejected('storage_record_head_corrupt');
            }

            return $record;
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    public function listCurrentRecords(
        StorageRecordListQuery $query,
        string $actor,
    ): StorageRecordListPage {
        $this->assertActor($actor);
        $this->assertSchemaId($query->schemaId);
        if ($query->limit < 1 || $query->limit > 100) {
            throw new StorageRejected('storage_record_list_limit_invalid');
        }
        if ($this->queryScopeProvider === null
            || !$this->queryScopeProvider->supports(self::RECORD_LIST_RESOURCE_TYPE, 'storage.record.list')) {
            throw new StorageRejected('storage_record_list_scope_missing');
        }
        if (!is_string($this->recordListCursorKey) || strlen($this->recordListCursorKey) < 32) {
            throw new StorageRejected('storage_record_list_cursor_key_missing');
        }

        $resourceType = self::RECORD_LIST_RESOURCE_TYPE;
        $context = ['resource_type' => $resourceType];
        $decision = $this->queryScopeProvider->explain(
            $resourceType,
            $actor,
            'storage.record.list',
            $context,
        );
        if (!$decision->isAllowed()) {
            throw new StorageRejected('storage_record_list_scope_denied');
        }
        if ($decision->operation !== 'storage.record.list' || $decision->actor !== $actor) {
            throw new StorageRejected('storage_record_list_scope_invalid');
        }

        $requestedFilters = $this->normalizeListFilters($query->filters, null, 'caller');
        $scopedQuery = $this->queryScopeProvider->scope(
            ['schema_id' => $query->schemaId, 'filters' => $requestedFilters],
            $actor,
            'storage.record.list',
            $context,
        );
        $scopedKeys = array_keys($scopedQuery);
        sort($scopedKeys, SORT_STRING);
        if ($scopedKeys !== ['filters', 'schema_id']
            || ($scopedQuery['schema_id'] ?? null) !== $query->schemaId
            || !is_array($scopedQuery['filters'] ?? null)) {
            throw new StorageRejected('storage_record_list_scope_invalid');
        }

        $this->authorizer->assertAllowed($actor, 'storage.record.list');
        $this->shortTokenSchemas->assertReachable($actor, $query->schemaId);

        try {
            $schemaHead = $this->database->table('larena_storage_schemas')
                ->where('schema_id', $query->schemaId)
                ->first();
            if (!$schemaHead instanceof stdClass) {
                throw new StorageRejected('storage_record_list_schema_unknown');
            }
            $schema = $this->schemaVersion(new StorageSchemaVersionRef(
                $query->schemaId,
                (int) $schemaHead->current_version,
            ));
            if (!hash_equals((string) $schemaHead->current_hash, $schema->definitionHash)) {
                throw new StorageRejected('storage_schema_definition_corrupt');
            }

            /** @var array<string, array{operator: string, value: mixed}> $rawScopedFilters */
            $rawScopedFilters = $scopedQuery['filters'];
            $normalizedRequestedFilters = $this->normalizeListFilters($requestedFilters, $schema, 'caller');
            $filters = $this->normalizeListFilters($rawScopedFilters, $schema, 'provider');
            foreach ($normalizedRequestedFilters as $field => $filter) {
                if (($filters[$field] ?? null) !== $filter) {
                    throw new StorageRejected('storage_record_list_scope_invalid');
                }
            }
            $queryIdentity = hash('sha256', $this->canonicalJson([
                'schema_id' => $query->schemaId,
                'filters' => $normalizedRequestedFilters,
            ]));
            $scopeIdentity = hash('sha256', $this->canonicalJson([
                'actor' => $decision->actor,
                'target' => $decision->target,
                'reason_code' => $decision->reasonCode,
                'scoped_query' => ['schema_id' => $query->schemaId, 'filters' => $filters],
            ]));
            $afterRecordId = $this->decodeListContinuation(
                $query->continuation,
                $queryIdentity,
                $scopeIdentity,
            );

            $builder = $this->database->table('larena_storage_records as heads')
                ->join('larena_storage_record_versions as versions', static function ($join): void {
                    $join->on('versions.schema_id', '=', 'heads.schema_id')
                        ->on('versions.record_id', '=', 'heads.record_id')
                        ->on('versions.revision', '=', 'heads.current_revision');
                })
                ->where('heads.schema_id', $query->schemaId)
                ->where('heads.current_schema_version', '<=', $schema->ref->version)
                ->orderBy('heads.record_id')
                ->limit($query->limit + 1)
                ->select([
                    'versions.schema_id',
                    'versions.record_id',
                    'versions.revision',
                    'versions.owner_ref',
                    'versions.schema_version',
                    'versions.values_json',
                    'versions.content_hash',
                    'versions.operation',
                    'versions.created_by',
                    'versions.correlation_id',
                    'versions.created_at',
                    'heads.current_hash as head_hash',
                ]);
            if ($afterRecordId !== null) {
                $builder->where('heads.record_id', '>', $afterRecordId);
            }
            foreach ($filters as $field => $filter) {
                $names = $field === self::RECORD_SCOPE_FIELD ? $this->namesOfScope($filter['value']) : [];
                if (count($names) > 1) {
                    $builder->whereIn('versions.values_json->' . $field, $names);
                } else {
                    $builder->where('versions.values_json->' . $field, '=', $filter['value']);
                }
            }

            /** @var list<stdClass> $rows */
            $rows = $builder->get()->all();
            $hasMore = count($rows) > $query->limit;
            if ($hasMore) {
                array_pop($rows);
            }
            $items = [];
            foreach ($rows as $row) {
                $record = $this->hydrateRecordVersion($row);
                if ($record->schema->version > $schema->ref->version
                    || !hash_equals($record->contentHash, (string) $row->head_hash)) {
                    throw new StorageRejected('storage_record_head_corrupt');
                }
                // A version written under an older schema version reads through the converter.
                $items[] = new StorageRecordListItem(
                    $record->ref,
                    $record->schema,
                    $this->publicValues($schema, $this->converter->convert(
                        $query->schemaId,
                        $record->schema->version,
                        $schema->ref->version,
                        $record->values,
                    )),
                );
            }

            $continuation = null;
            if ($hasMore && $items !== []) {
                $last = $items[array_key_last($items)];
                $continuation = $this->encodeListContinuation(
                    $last->ref->recordId,
                    $queryIdentity,
                    $scopeIdentity,
                );
            }

            return new StorageRecordListPage($items, $continuation);
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    public function readRecordHistory(
        string $schemaId,
        string $recordId,
        string $actor,
        ?int $before = null,
        int $limit = 20,
    ): StorageRecordHistoryPage {
        return $this->metrics->timeRead(fn (): StorageRecordHistoryPage => $this->recordHistory($schemaId, $recordId, $actor, $before, $limit));
    }

    private function recordHistory(string $schemaId, string $recordId, string $actor, ?int $before, int $limit): StorageRecordHistoryPage
    {
        $this->assertSchemaId($schemaId);
        $this->assertActor($actor);
        if (preg_match('/\Arecord-[a-f0-9]{32}\z/D', $recordId) !== 1 || $limit < 1 || $limit > 100
            || ($before !== null && $before < 2)) {
            throw new StorageRejected('storage_record_history_invalid');
        }
        $this->authorizer->assertAllowed($actor, self::HISTORY_READ_OPERATION);
        $this->shortTokenSchemas->assertReachable($actor, $schemaId);

        try {
            if (!$this->database->table('larena_storage_records')->where('schema_id', $schemaId)->where('record_id', $recordId)->exists()) {
                throw new StorageRejected('storage_record_unknown');
            }
            $query = $this->database->table('larena_storage_record_versions')
                ->where('schema_id', $schemaId)
                ->where('record_id', $recordId)
                ->orderByDesc('revision')
                ->limit($limit + 1);
            if ($before !== null) {
                $query->where('revision', '<', $before);
            }
            /** @var list<stdClass> $rows */
            $rows = $query->get()->all();
            $more = count($rows) > $limit;
            $versions = array_map($this->hydrateRecordVersion(...), array_slice($rows, 0, $limit));

            return new StorageRecordHistoryPage(
                $versions,
                $more && $versions !== [] ? $versions[count($versions) - 1]->ref->revision : null,
            );
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    public function projectPublicVersion(
        StorageRecordVersionRef $ref,
        bool $forUpdate = false,
    ): StoragePublicProjection
    {
        $record = $this->recordVersionInternal($ref, $forUpdate);
        $schema = $this->schemaVersion($record->schema, $forUpdate);
        $public = $this->publicValues($schema, $record->values);

        return new StoragePublicProjection($record->ref, $record->ownerRef, $record->schema, $public);
    }

    private function recordVersionInternal(
        StorageRecordVersionRef $ref,
        bool $forUpdate = false,
    ): StorageRecordVersion
    {
        try {
            $query = $this->database->table('larena_storage_record_versions')
                ->where('schema_id', $ref->schemaId)
                ->where('record_id', $ref->recordId)
                ->where('revision', $ref->revision);
            if ($forUpdate) {
                $query->lockForUpdate();
            }
            $row = $query->first();
            if (!$row instanceof stdClass) {
                throw new StorageRejected('storage_record_version_unknown');
            }

            return $this->hydrateRecordVersion($row);
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * The records' current versions, locked for a change of all of them ({@see self::updateTogether()}); null when the
     * storage or one of the records needs what only a change of its own asks: a record that is gone, damaged, archived
     * or changed since it was read, and a storage with encrypted, composed or governed fields or a reason for a change.
     *
     * @param list<string> $recordIds
     * @return array{schema: StorageSchemaVersion, versions: array<string, StorageRecordVersion>, created: array<string, string>}|null
     */
    public function lockTogether(StorageSchemaVersionRef $schema, array $recordIds, string $actor): ?array
    {
        $versions = $this->readAdminCurrentVersions($schema->schemaId, $recordIds, $actor);
        $heads = [];
        foreach ($this->database->table('larena_storage_records')
            ->where('schema_id', $schema->schemaId)
            ->whereIn('record_id', $recordIds)
            ->orderBy('record_id')
            ->lockForUpdate()
            ->get() as $head) {
            $heads[(string) $head->record_id] = $head;
        }
        $current = [];
        $created = [];
        foreach ($recordIds as $recordId) {
            $version = $versions[$recordId] ?? null;
            $head = $heads[$recordId] ?? null;
            if ($version === null || $head === null
                || (int) $head->current_revision !== $version->ref->revision
                || (string) $head->owner_ref !== $version->ownerRef
                || (int) $head->current_schema_version !== $version->schema->version
                || $version->schema->version > $schema->version
                || !hash_equals($version->contentHash, (string) $head->current_hash)
                || $this->rules->whyNotChangeable($version->operation, 'update') !== null) {
                return null;
            }
            $current[$recordId] = $version;
            $created[$recordId] = (string) $head->created_at;
        }
        if ($this->rules->whyNotWritable($schema->schemaId, ...$recordIds) !== null) {
            return null;
        }
        $schemaHead = $this->database->table('larena_storage_schemas')->where('schema_id', $schema->schemaId)->sharedLock()->first();
        $schemaVersion = $this->loadSchemaVersion($schema, 'shared');
        if (!$schemaHead instanceof stdClass
            || (int) $schemaHead->current_version !== $schema->version
            || !hash_equals((string) $schemaHead->current_hash, $schemaVersion->definitionHash)
            || $schemaVersion->reasonRequired
            || RecordWriteRules::governs($schemaVersion)
            || StorageEncryptionPolicy::encryptedKeys($schemaVersion->fields) !== []
            || self::compositionFields($schemaVersion) !== []) {
            return null;
        }

        return ['schema' => $schemaVersion, 'versions' => $current, 'created' => $created];
    }

    /**
     * The next version of each record locked by {@see self::lockTogether()}, in the same transaction: what
     * compareAndSwap() writes for each, in a number of queries that does not grow with the records. The events are
     * returned, not sent: their order among the caller's own is the caller's.
     *
     * @param array{schema: StorageSchemaVersion, versions: array<string, StorageRecordVersion>, created: array<string, string>} $locked
     * @param array<string, array<string, mixed>> $values by record, every locked one
     * @return array{versions: array<string, StorageRecordVersion>, events: array<string, StorageSecurityEvent>}
     */
    public function updateTogether(array $locked, #[\SensitiveParameter] array $values, string $actor, ?string $correlationId): array
    {
        $schema = $locked['schema'];
        $this->assertActor($actor);
        $this->authorizer->assertAllowed($actor, 'storage.record.update');
        $this->shortTokenSchemas->assertReachable($actor, $schema->ref->schemaId, PackageSchemaRights::CHANGE);
        // The site's data rules answer for a storage and a scope, not for a record.
        $scopes = [];
        foreach ($values as $next) {
            $scopes[(string) ($next['larena_scope_ref'] ?? '')] ??= $next;
        }
        foreach ($scopes as $next) {
            $this->assertDataWrite($schema->ref, $next, StorageDataWrites::EDIT);
        }

        try {
            return $this->metrics->timeWrite('update', fn (): array => StorageTransaction::write($this->database,
                fn (): array => $this->updateTogetherWithin($locked, $values, $actor, $correlationId)));
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isConstraint($exception) || DatabaseFailure::isBusy($exception)) {
                throw new StorageConflict('storage_record_revision_conflict', DatabaseFailure::isBusy($exception) ? $exception : null);
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * @param array{schema: StorageSchemaVersion, versions: array<string, StorageRecordVersion>, created: array<string, string>} $locked
     * @param array<string, array<string, mixed>> $values
     * @return array{versions: array<string, StorageRecordVersion>, events: array<string, StorageSecurityEvent>}
     */
    private function updateTogetherWithin(array $locked, #[\SensitiveParameter] array $values, string $actor, ?string $correlationId): array
    {
        $schema = $locked['schema'];
        $now = $this->timestamp();
        $written = [];
        $rows = [];
        $views = [];
        foreach ($locked['versions'] as $recordId => $version) {
            $next = $this->storedValues($schema, $recordId, $values[$recordId], []);
            $json = $this->canonicalJson($next);
            $record = new StorageRecordVersion(
                new StorageRecordVersionRef($schema->ref->schemaId, $recordId, $version->ref->revision + 1),
                $version->ownerRef,
                $schema->ref,
                $next,
                hash('sha256', $json),
                'update',
                $actor,
                $this->correlationId($correlationId, 'storage-record'),
                $now,
            );
            $written[$recordId] = $record;
            $rows[] = $this->versionRow($record, $json);
            $views[] = ['record_id' => $recordId, 'revision' => $record->ref->revision, 'values' => $next, 'content_hash' => $record->contentHash,
                'created_at' => $locked['created'][$recordId], 'updated_at' => $now];
        }
        foreach (array_chunk($written, self::TOGETHER) as $chunk) {
            $this->moveHeads($schema->ref, $chunk, $now);
        }
        foreach (array_chunk($rows, self::TOGETHER) as $chunk) {
            $this->database->table('larena_storage_record_versions')->insert($chunk);
        }
        $this->views?->recordsWritten($schema, $views);

        return ['versions' => $written, 'events' => array_map(
            fn (StorageRecordVersion $record): StorageSecurityEvent => $this->recordEvent('storage.record.updated', $record, $actor, (string) $record->correlationId),
            $written,
        )];
    }

    /**
     * Each head to its next revision, from the one the change was made of: a head another change moved is not written,
     * and the whole change is refused.
     *
     * @param list<StorageRecordVersion> $written
     */
    private function moveHeads(StorageSchemaVersionRef $schema, array $written, string $now): void
    {
        $grammar = $this->database->table('larena_storage_records')->getGrammar();
        $column = static fn (string $name): string => $grammar->wrap($name);
        $hashes = [];
        $heads = [];
        foreach ($written as $record) {
            array_push($hashes, $record->ref->recordId, $record->contentHash);
            array_push($heads, $record->ref->recordId, $record->ownerRef, $record->ref->revision - 1);
        }
        $moved = $this->database->affectingStatement(
            'update ' . $grammar->wrapTable('larena_storage_records')
            . ' set ' . $column('current_revision') . ' = ' . $column('current_revision') . ' + 1, '
            . $column('current_schema_version') . ' = ?, ' . $column('updated_at') . ' = ?, '
            . $column('current_hash') . ' = case ' . $column('record_id') . str_repeat(' when ? then ?', count($written)) . ' end'
            . ' where ' . $column('schema_id') . ' = ? and ('
            . implode(' or ', array_fill(0, count($written), '(' . $column('record_id') . ' = ? and ' . $column('owner_ref') . ' = ? and ' . $column('current_revision') . ' = ?)'))
            . ')',
            [$schema->version, $now, ...$hashes, $schema->schemaId, ...$heads],
        );
        if ($moved !== count($written)) {
            throw new StorageConflict('storage_record_revision_conflict');
        }
    }

    /** @return array<string, int|string|null> */
    private function versionRow(StorageRecordVersion $record, string $valuesJson): array
    {
        return [
            'schema_id' => $record->ref->schemaId,
            'record_id' => $record->ref->recordId,
            'revision' => $record->ref->revision,
            'owner_ref' => $record->ownerRef,
            'schema_version' => $record->schema->version,
            'values_json' => $valuesJson,
            'content_hash' => $record->contentHash,
            'operation' => $record->operation,
            'created_by' => $record->createdBy,
            'correlation_id' => $record->correlationId,
            'created_at' => $record->createdAt,
        ];
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private function writeNextVersion(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $actor,
        string $correlationId,
        string $operation,
        ?string $reason = null,
    ): StorageWriteResult {
        try {
            return StorageTransaction::write($this->database, fn (): StorageWriteResult => $this->writeNextVersionWithin(
                $ownerRef,
                $expected,
                $schema,
                $values,
                $actor,
                $correlationId,
                $operation,
                $reason,
            ));
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isConstraint($exception) || DatabaseFailure::isBusy($exception)) {
                throw new StorageConflict('storage_record_revision_conflict', DatabaseFailure::isBusy($exception) ? $exception : null);
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * The next version of one record, inside the caller's transaction: the checks, the head, the version, the
     * витрина row and the Audit event. Errors are the caller's to map.
     *
     * @param array<array-key, mixed> $values
     */
    private function writeNextVersionWithin(
        string $ownerRef,
        StorageRecordVersionRef $expected,
        StorageSchemaVersionRef $schema,
        #[\SensitiveParameter] array $values,
        string $actor,
        string $correlationId,
        string $operation,
        ?string $reason,
    ): StorageWriteResult {
                // An archived space takes no write of its records, archiving and restoring them included.
                $this->rules->assertWritable($expected->schemaId, $expected->recordId);
                // Shared, as in create: only the record's own head is taken for update.
                $schemaHead = $this->database->table('larena_storage_schemas')
                    ->where('schema_id', $schema->schemaId)
                    ->sharedLock()
                    ->first();
                $schemaVersion = $this->loadSchemaVersion($schema, 'shared');
                if (!$schemaHead instanceof stdClass
                    || (int) $schemaHead->current_version !== $schema->version
                    || !hash_equals((string) $schemaHead->current_hash, $schemaVersion->definitionHash)) {
                    throw new StorageRejected('storage_record_schema_not_current');
                }
                $taken = $this->targetsTaken->exchangeArray([]);
                if ($operation !== RecordWriteRules::ARCHIVING_OPERATION && !isset($taken[self::versionKey($expected)])) {
                    $this->lockTargetsOf($schemaVersion, [[$expected, $operation === 'restore' ? null : $values]]);
                }
                $encrypted = StorageEncryptionPolicy::encryptedKeys($schemaVersion->fields);
                // A schema with rules over the values reads the current ones: what a change keeps, what it may change.
                $governed = RecordWriteRules::governs($schemaVersion);
                // So does a schema with page documents while their check is bound: a document kept as it was is not asked.
                $composed = $this->compositionWrites !== null && self::compositionFields($schemaVersion) !== [];
                $head = $this->database->table('larena_storage_records')
                    ->where('record_id', $expected->recordId)
                    ->where('schema_id', $expected->schemaId)
                    ->lockForUpdate()
                    ->first();
                if (!$head instanceof stdClass) {
                    throw new StorageRejected('storage_record_unknown');
                }
                if ((string) $head->owner_ref !== $ownerRef) {
                    throw new StorageRejected('storage_record_owner_mismatch');
                }
                if ($schemaVersion->ref->schemaId !== $expected->schemaId) {
                    throw new StorageRejected('storage_record_schema_mismatch');
                }
                if ((int) $head->current_revision !== $expected->revision) {
                    throw new StorageConflict('storage_record_revision_conflict');
                }
                // The stored hash of the expected version is compared with the head's; the
                // version is not decoded and hashed again, so a write hashes once.
                $expectedVersion = $this->database->table('larena_storage_record_versions')
                    ->where('schema_id', $expected->schemaId)
                    ->where('record_id', $expected->recordId)
                    ->where('revision', $expected->revision)
                    ->sharedLock()
                    ->first($encrypted === [] && !$governed && !$composed ? ['owner_ref', 'schema_version', 'content_hash', 'operation'] : ['owner_ref', 'schema_version', 'content_hash', 'operation', 'values_json']);
                if (!$expectedVersion instanceof stdClass) {
                    throw new StorageRejected('storage_record_version_unknown');
                }
                // An archived record takes no change but its restore (owner decision В-1 а, 2026-12-08), in every schema
                // and whoever writes: its current version is the one read under the head's lock.
                $this->rules->assertChangeable((string) $expectedVersion->operation, $operation);
                // The current version may be at an older schema version: a field change rewrites
                // no version, and the caller's values are normalized against the current one.
                if ((string) $expectedVersion->owner_ref !== $ownerRef
                    || (int) $expectedVersion->schema_version !== (int) $head->current_schema_version
                    || (int) $expectedVersion->schema_version > $schema->version
                    || !hash_equals((string) $expectedVersion->content_hash, (string) $head->current_hash)) {
                    throw new StorageRejected('storage_record_head_corrupt');
                }
                // The previous version's envelopes: an unchanged encrypted value keeps its ciphertext.
                $previous = $encrypted === [] && !$governed && !$composed ? [] : $this->normalizer->decodeValues((string) $expectedVersion->values_json);
                if ($governed) {
                    $values = RecordWriteRules::keptValues($schemaVersion, $previous, $values);
                }
                $normalizedValues = $this->storedValues($schemaVersion, $expected->recordId, $values, $previous,
                    $governed ? RecordWriteRules::mustHold($schemaVersion, $previous) : []);
                if ($governed) {
                    RecordWriteRules::assertCreateOnly($schemaVersion, $previous, $normalizedValues);
                    $this->assertReferencesReachable($schemaVersion, $actor, $previous, $normalizedValues);
                    $this->rules->assertReferences($this->database, $schemaVersion, $previous, $normalizedValues, $operation);
                    $this->rules->writeKeys(
                        $this->database,
                        $schemaVersion,
                        $expected->recordId,
                        RecordWriteRules::keysOf($schemaVersion, $previous, (string) $expectedVersion->operation === RecordWriteRules::ARCHIVING_OPERATION),
                        RecordWriteRules::keysOf($schemaVersion, $normalizedValues, $operation === RecordWriteRules::ARCHIVING_OPERATION),
                    );
                }
                if ($composed) {
                    $normalizedValues = $this->keptCompositions($schemaVersion, $actor, $previous, $normalizedValues);
                }
                $valuesJson = $this->canonicalJson($normalizedValues);
                $contentHash = hash('sha256', $valuesJson);
                $nextRevision = $expected->revision + 1;
                $now = $this->timestamp();

                $updated = $this->database->table('larena_storage_records')
                    ->where('record_id', $expected->recordId)
                    ->where('schema_id', $expected->schemaId)
                    ->where('owner_ref', $ownerRef)
                    ->where('current_revision', $expected->revision)
                    ->update([
                        'current_revision' => $nextRevision,
                        'current_schema_version' => $schema->version,
                        'current_hash' => $contentHash,
                        'updated_at' => $now,
                    ]);
                if ($updated !== 1) {
                    throw new StorageConflict('storage_record_revision_conflict');
                }

                $this->insertRecordVersion(
                    $schema,
                    $expected->recordId,
                    $nextRevision,
                    $ownerRef,
                    $valuesJson,
                    $contentHash,
                    $operation,
                    $actor,
                    $correlationId,
                    $now,
                );
                $this->views?->recordWritten(
                    $schemaVersion,
                    $expected->recordId,
                    $nextRevision,
                    $this->viewValues($schemaVersion, $normalizedValues),
                    $contentHash,
                    (string) $head->created_at,
                    $now,
                );
                $record = new StorageRecordVersion(
                    new StorageRecordVersionRef($schema->schemaId, $expected->recordId, $nextRevision),
                    $ownerRef,
                    $schema,
                    $normalizedValues,
                    $contentHash,
                    $operation,
                    $actor,
                    $correlationId,
                    $now,
                );
                $this->emitRecord('storage.record.' . match ($operation) {
                    'delete' => 'deleted',
                    'restore' => 'restored',
                    default => 'updated',
                }, $record, $actor, $correlationId, $reason);

                return new StorageWriteResult($record);
    }

    /**
     * For a writer that locks the record itself before compareAndSwap() or transition() (the workbench): locks what the
     * change will ask about first (RecordWriteRules::targetsBefore()), in the writer's transaction and before that lock.
     * Writes nothing and refuses nothing; the write that follows asks its rules as always. A write with no reference to
     * ask about makes no query.
     *
     * @internal
     * @param array<array-key, array<string, mixed>> $fields the storage's fields, to tell without a query that it has no reference
     * @param array<array-key, mixed>|null $values what is written; null when the record's own values are
     */
    public function lockReferenceTargets(StorageSchemaVersionRef $schema, array $fields, StorageRecordVersionRef $expected, #[\SensitiveParameter] ?array $values, string $structureId): void
    {
        if (array_filter($fields, static fn (array $field): bool => ($field['type'] ?? null) === 'record') === []) {
            return;
        }
        $this->lockTargetsOf($this->loadSchemaVersion($schema, 'shared'), [[$expected, $values]], $structureId);
        $this->targetsTaken->exchangeArray([self::versionKey($expected) => true]);
    }

    /**
     * The writer's transaction has ended, and with it the locks it took.
     *
     * @internal
     */
    public function forgetReferenceTargets(): void
    {
        $this->targetsTaken->exchangeArray([]);
    }

    /**
     * @param list<array{0: StorageRecordVersionRef, 1: array<array-key, mixed>|null}> $changes the versions changed, each
     *     with the values written (null: the version's own)
     */
    private function lockTargetsOf(StorageSchemaVersion $schema, #[\SensitiveParameter] array $changes, ?string $structureId = null): void
    {
        $targets = [];
        foreach ($changes as [$expected, $values]) {
            if (!RecordWriteRules::mayAskReferences($schema->fields, $values)) {
                continue;
            }
            // The version the write names never changes its references: the head, once locked, is compared with it.
            $previous = $this->database->table('larena_storage_record_versions')
                ->where('schema_id', $expected->schemaId)
                ->where('record_id', $expected->recordId)
                ->where('revision', $expected->revision)
                ->value('values_json');
            if (is_string($previous)) {
                array_push($targets, ...RecordWriteRules::targetsBefore($schema, $expected->recordId, $this->normalizer->decodeValues($previous), $values, $structureId));
            }
        }
        RecordWriteRules::lockTargets($this->database, array_values(array_unique($targets)));
    }

    private static function versionKey(StorageRecordVersionRef $ref): string
    {
        return $ref->schemaId . '#' . $ref->recordId . '#' . $ref->revision;
    }

    /**
     * @return list<StorageWriteResult>
     */
    private function switchPrimaryVersions(
        StorageSchemaVersionRef $schema,
        string $flagField,
        ?StorageRecordVersionRef $from,
        StorageRecordVersionRef $to,
        string $actor,
        ?string $groupField,
        ?string $correlationId,
        ?string $reason,
    ): array {
        $this->assertActor($actor);
        $reason = $this->changeReason($reason);
        $fieldKey = '/\A[a-z][a-z0-9_]{0,63}\z/D';
        if (preg_match($fieldKey, $flagField) !== 1
            || ($groupField !== null && (preg_match($fieldKey, $groupField) !== 1 || $groupField === $flagField))
            || $to->schemaId !== $schema->schemaId
            || ($from !== null && ($from->schemaId !== $schema->schemaId || $from->recordId === $to->recordId))) {
            throw new StorageRejected('storage_record_primary_invalid');
        }
        $this->assertReasonGiven($schema, $reason);
        $this->authorizer->assertAllowed($actor, 'storage.record.update');
        $this->shortTokenSchemas->assertReachable($actor, $schema->schemaId, PackageSchemaRights::CHANGE);
        $correlationId = $this->correlationId($correlationId, 'storage-record');

        try {
            return StorageTransaction::write($this->database, function () use ($schema, $flagField, $from, $to, $actor, $groupField, $correlationId, $reason): array {
                $schemaVersion = $this->loadSchemaVersion($schema, 'shared');
                $fields = [];
                foreach ($schemaVersion->fields as $field) {
                    $fields[(string) $field['key']] = $field;
                }
                $encrypted = StorageEncryptionPolicy::encryptedKeys($schemaVersion->fields);
                // A schema that declares its main record names the group: the caller's is the declared one or none.
                $declared = $schemaVersion->rules['primary'] ?? null;
                if ($declared !== null && $declared['field'] === $flagField) {
                    $declaredGroup = $declared['group'][0] ?? null;
                    if ($groupField !== null && $groupField !== $declaredGroup) {
                        throw new StorageRejected('storage_record_primary_invalid');
                    }
                    $groupField = $declaredGroup;
                }
                if (($fields[$flagField]['type'] ?? null) !== 'boolean' || in_array($flagField, $encrypted, true)
                    || ($groupField !== null && (!isset($fields[$groupField]) || in_array($groupField, $encrypted, true)))) {
                    throw new StorageRejected('storage_record_primary_invalid');
                }
                // Only the flag changes, so of what the two name only their owner is asked: taken before any record of
                // the group, as every write takes it.
                $switched = $from === null ? [$to] : [$from, $to];
                $this->lockTargetsOf($schemaVersion, array_map(static fn (StorageRecordVersionRef $ref): array => [$ref, null], $switched));
                $taken = array_fill_keys(array_map(self::versionKey(...), $switched), true);
                // The new main record's group value, read from its current version under the head's lock.
                $toHead = $this->database->table('larena_storage_records')
                    ->where('schema_id', $schema->schemaId)
                    ->where('record_id', $to->recordId)
                    ->lockForUpdate()
                    ->first();
                if (!$toHead instanceof stdClass) {
                    throw new StorageRejected('storage_record_unknown');
                }
                $groupValue = null;
                if ($groupField !== null) {
                    $groupValue = $this->currentValues($schema->schemaId, $toHead)[$groupField] ?? null;
                    if (!is_scalar($groupValue)) {
                        throw new StorageRejected('storage_record_primary_invalid');
                    }
                }
                // Every head of the group, locked in one order: a second switch in the group waits here and then
                // reads what the first wrote.
                $group = $this->database->table('larena_storage_records as heads')
                    ->join('larena_storage_record_versions as versions', static function ($join): void {
                        $join->on('versions.schema_id', '=', 'heads.schema_id')
                            ->on('versions.record_id', '=', 'heads.record_id')
                            ->on('versions.revision', '=', 'heads.current_revision');
                    })
                    ->where('heads.schema_id', $schema->schemaId)
                    ->orderBy('heads.record_id')
                    ->limit(self::PRIMARY_GROUP_LIMIT + 1)
                    ->lockForUpdate()
                    ->select(['heads.record_id', 'heads.owner_ref', 'heads.current_revision', 'heads.current_hash', 'versions.schema_version', 'versions.operation', 'versions.values_json', 'versions.content_hash']);
                if ($groupField !== null) {
                    $group->where('versions.values_json->' . $groupField, '=', $groupValue);
                }
                /** @var list<stdClass> $rows */
                $rows = $group->get()->all();
                if (count($rows) > self::PRIMARY_GROUP_LIMIT) {
                    throw new StorageRejected('storage_record_primary_group_too_large');
                }
                $members = [];
                $mains = [];
                $fromArchived = false;
                foreach ($rows as $row) {
                    if (!hash_equals((string) $row->content_hash, (string) $row->current_hash)) {
                        throw new StorageRejected('storage_record_head_corrupt');
                    }
                    $values = $this->converter->convert(
                        $schema->schemaId,
                        (int) $row->schema_version,
                        $schema->version,
                        $this->normalizer->decodeValues((string) $row->values_json),
                    );
                    // The database compared the group value as JSON; the exact value decides.
                    if ($groupField !== null && ($values[$groupField] ?? null) !== $groupValue) {
                        continue;
                    }
                    $members[(string) $row->record_id] = ['row' => $row, 'values' => $values];
                    if (($values[$flagField] ?? null) !== true) {
                        continue;
                    }
                    // An archived record is no main one (as the `primary` rule has it): it takes no place in the group.
                    if ((string) $row->operation !== RecordWriteRules::ARCHIVING_OPERATION) {
                        $mains[] = (string) $row->record_id;
                    } elseif ((string) $row->record_id === $from?->recordId) {
                        $fromArchived = true;
                    }
                }
                if (!isset($members[$to->recordId]) || ($from !== null && !isset($members[$from->recordId]))) {
                    throw new StorageRejected('storage_record_primary_invalid');
                }
                foreach ($from === null ? [$to] : [$from, $to] as $expected) {
                    if ((int) $members[$expected->recordId]['row']->current_revision !== $expected->revision) {
                        throw new StorageConflict('storage_record_revision_conflict');
                    }
                }
                // The main one until now, when it is archived, stays as it is: an archived record takes no change.
                $former = $fromArchived ? null : $from;
                if ($mains !== ($former === null ? [] : [$former->recordId])) {
                    throw new StorageConflict('storage_record_primary_conflict');
                }
                $written = [];
                foreach ($former === null ? [[$to, true]] : [[$former, false], [$to, true]] as [$expected, $main]) {
                    $member = $members[$expected->recordId];
                    $values = $member['values'];
                    $values[$flagField] = $main;
                    $this->assertDataWrite($schema, $values, StorageDataWrites::EDIT);
                    $this->targetsTaken->exchangeArray($taken);
                    $written[] = $this->writeNextVersionWithin(
                        (string) $member['row']->owner_ref,
                        $expected,
                        $schema,
                        $values,
                        $actor,
                        $correlationId,
                        'update',
                        $reason,
                    );
                }

                return $written;
            });
        } catch (StorageRejected $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (DatabaseFailure::isConstraint($exception) || DatabaseFailure::isBusy($exception)) {
                throw new StorageConflict('storage_record_revision_conflict', DatabaseFailure::isBusy($exception) ? $exception : null);
            }
            throw StoragePersistenceFailed::from($exception);
        } catch (Throwable $exception) {
            throw StoragePersistenceFailed::from($exception);
        }
    }

    /**
     * The values of a head's current version, converted to the schema's current version.
     *
     * @return array<string, mixed>
     */
    private function currentValues(string $schemaId, stdClass $head): array
    {
        $version = $this->recordVersionInternal(new StorageRecordVersionRef($schemaId, (string) $head->record_id, (int) $head->current_revision));
        $current = $this->database->table('larena_storage_schemas')->where('schema_id', $schemaId)->value('current_version');

        return $this->converter->convert($schemaId, $version->schema->version, (int) $current, $version->values);
    }

    private function insertRecordVersion(
        StorageSchemaVersionRef $schema,
        string $recordId,
        int $revision,
        string $ownerRef,
        string $valuesJson,
        string $contentHash,
        string $operation,
        string $actor,
        string $correlationId,
        string $createdAt,
    ): void {
        $this->database->table('larena_storage_record_versions')->insert([
            'schema_id' => $schema->schemaId,
            'record_id' => $recordId,
            'revision' => $revision,
            'owner_ref' => $ownerRef,
            'schema_version' => $schema->version,
            'values_json' => $valuesJson,
            'content_hash' => $contentHash,
            'operation' => $operation,
            'created_by' => $actor,
            'correlation_id' => $correlationId,
            'created_at' => $createdAt,
        ]);
    }

    /**
     * The values a version stores: normalized and validated, its encrypted fields sealed (envelopes only). Refused
     * before anything is written when the schema has an encrypted field and no sealer.
     *
     * @param array<array-key, mixed> $values
     * @param array<string, mixed> $previous the stored values of the version before (envelopes to reuse)
     * @param list<string> $mustHold the fields the write must leave with a value (RecordWriteRules::mustHold())
     * @return array<string, mixed>
     */
    private function storedValues(StorageSchemaVersion $schema, string $recordId, #[\SensitiveParameter] array $values, array $previous, array $mustHold = []): array
    {
        // An envelope given for a field that is no longer encrypted (a decrypt run is opening it) is opened too.
        if (StorageEncryptionPolicy::encryptedKeys($schema->fields) === [] && StorageFieldSealer::envelopeKeys($values) === []) {
            return $this->normalizer->normalizeValues($schema, $values, false, $mustHold);
        }
        if ($this->sealer === null) {
            throw new StorageRejected(StorageEncryptionPolicy::UNAVAILABLE);
        }

        return $this->sealer->sealRecord($this->normalizer, $schema, $recordId, $values, $previous, $mustHold);
    }

    /**
     * What the витрина may see of stored values: everything but the encrypted fields.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function viewValues(StorageSchemaVersion $schema, array $values): array
    {
        return StorageFieldSealer::withoutEncrypted(StorageEncryptionPolicy::encryptedKeys($schema->fields), $values);
    }

    private function hydrateSchemaVersion(stdClass $row): StorageSchemaVersion
    {
        try {
            $definition = $this->normalizer->normalize(
                $this->decodeObject((string) $row->definition, 'storage_schema_definition_corrupt'),
                false,
            );
        } catch (StorageRejected) {
            throw new StorageRejected('storage_schema_definition_corrupt');
        }
        $definitionHash = hash('sha256', $this->canonicalJson($definition));
        if (!hash_equals((string) $row->definition_hash, $definitionHash)
            || (string) $row->schema_id !== $definition['schema_id']
            || (string) $row->owner_package !== $definition['owner_package']) {
            throw new StorageRejected('storage_schema_definition_corrupt');
        }

        return new StorageSchemaVersion(
            new StorageSchemaVersionRef((string) $row->schema_id, (int) $row->version),
            (string) $row->owner_package,
            $definition['fields'],
            $definitionHash,
            (string) $row->created_by,
            $row->correlation_id === null ? null : (string) $row->correlation_id,
            (string) $row->created_at,
            ($definition['reason_required'] ?? false) === true,
            StorageSchemaVersion::rulesOf($definition),
        );
    }

    private function hydrateRecordVersion(stdClass $row): StorageRecordVersion
    {
        $values = $this->normalizer->decodeValues((string) $row->values_json);
        $contentHash = hash('sha256', $this->canonicalJson($values));
        if (!hash_equals((string) $row->content_hash, $contentHash)) {
            throw new StorageRejected('storage_record_values_corrupt');
        }

        return new StorageRecordVersion(
            new StorageRecordVersionRef((string) $row->schema_id, (string) $row->record_id, (int) $row->revision),
            (string) $row->owner_ref,
            new StorageSchemaVersionRef((string) $row->schema_id, (int) $row->schema_version),
            $values,
            $contentHash,
            (string) $row->operation,
            (string) $row->created_by,
            $row->correlation_id === null ? null : (string) $row->correlation_id,
            (string) $row->created_at,
        );
    }

    /**
     * @param array<array-key, mixed> $filters
     * @return array<string, array{operator: 'eq', value: scalar|null}>
     */
    private function normalizeListFilters(
        array $filters,
        ?StorageSchemaVersion $schema,
        string $surface,
    ): array
    {
        $reasonPrefix = $surface === 'provider'
            ? 'storage_record_list_scope_filter_'
            : 'storage_record_list_filter_';
        if ($filters !== [] && array_is_list($filters)) {
            throw new StorageRejected($reasonPrefix . 'collection_invalid');
        }
        $fields = [];
        if ($schema !== null) {
            foreach ($schema->fields as $field) {
                $fields[(string) $field['key']] = $field;
            }
        }
        $normalized = [];
        foreach ($filters as $field => $filter) {
            if (!is_string($field) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $field) !== 1 || !is_array($filter)) {
                throw new StorageRejected($reasonPrefix . 'invalid');
            }
            $keys = array_keys($filter);
            sort($keys, SORT_STRING);
            if ($keys !== ['operator', 'value'] || ($filter['operator'] ?? null) !== 'eq') {
                throw new StorageRejected($reasonPrefix . 'operator_unknown');
            }
            $value = $filter['value'] ?? null;
            if (!is_scalar($value) && $value !== null) {
                throw new StorageRejected($reasonPrefix . 'invalid');
            }
            if ($schema !== null) {
                if (!isset($fields[$field])) {
                    throw new StorageRejected($reasonPrefix . 'field_unknown');
                }
                if (StorageEncryptionPolicy::isEncrypted($fields[$field])) {
                    throw new StorageRejected(StorageEncryptionPolicy::FILTER_UNSUPPORTED);
                }
                $visibility = $fields[$field]['visibility'] ?? null;
                if ($surface === 'caller' && $visibility !== 'public') {
                    throw new StorageRejected('storage_record_list_filter_field_not_public');
                }
                if ($surface === 'provider' && !in_array($visibility, ['public', 'protected'], true)) {
                    throw new StorageRejected('storage_record_list_scope_filter_field_forbidden');
                }
                $result = $this->propertyTypes->normalizeAndValidate(
                    (string) $fields[$field]['type'],
                    (int) $fields[$field]['type_version'],
                    $value,
                    is_array($fields[$field]['constraints'] ?? null) ? $fields[$field]['constraints'] : [],
                );
                if (!$result->canBePersistedByOwner()) {
                    throw new StorageRejected($reasonPrefix . 'value_invalid');
                }
                $value = $result->normalizedValue;
            }
            $normalized[$field] = ['operator' => 'eq', 'value' => $value];
        }
        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /** @return list<string> the names of the scope a value names, itself first; none when it names no scope */
    private function namesOfScope(mixed $value): array
    {
        if ($this->scopeNames === null || !is_string($value) || $value === '') {
            return [];
        }

        return array_values(array_unique([$value, ...($this->scopeNames)($value)]));
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function publicValues(StorageSchemaVersion $schema, array $values): array
    {
        $public = [];
        foreach ($schema->fields as $field) {
            $key = (string) $field['key'];
            if (($field['visibility'] ?? null) === 'public' && array_key_exists($key, $values)) {
                $public[$key] = $values[$key];
            }
        }

        return $public;
    }

    private function decodeListContinuation(?string $continuation, string $queryIdentity, string $scopeIdentity): ?string
    {
        if ($continuation === null) {
            return null;
        }
        if ($continuation === '' || strlen($continuation) > 2048) {
            throw new StorageRejected('storage_record_list_continuation_invalid');
        }
        $encoded = strtr($continuation, '-_', '+/');
        $padding = strlen($encoded) % 4;
        if ($padding !== 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }
        $json = base64_decode($encoded, true);
        if (!is_string($json)) {
            throw new StorageRejected('storage_record_list_continuation_invalid');
        }
        $payload = $this->decodeObject($json, 'storage_record_list_continuation_invalid');
        $keys = array_keys($payload);
        sort($keys, SORT_STRING);
        if ($keys !== ['after', 'query', 'scope', 'signature', 'version']
            || ($payload['version'] ?? null) !== 1
            || !is_string($payload['after'] ?? null)
            || !is_string($payload['query'] ?? null)
            || !is_string($payload['scope'] ?? null)
            || !is_string($payload['signature'] ?? null)) {
            throw new StorageRejected('storage_record_list_continuation_invalid');
        }
        $signed = [
            'version' => 1,
            'query' => $payload['query'],
            'scope' => $payload['scope'],
            'after' => $payload['after'],
        ];
        $expected = hash_hmac('sha256', $this->canonicalJson($signed), (string) $this->recordListCursorKey);
        if (!hash_equals($expected, $payload['signature'])
            || !hash_equals($queryIdentity, $payload['query'])
            || !hash_equals($scopeIdentity, $payload['scope'])
            || preg_match('/^record-[a-f0-9]{32}$/', $payload['after']) !== 1) {
            throw new StorageRejected('storage_record_list_continuation_invalid');
        }

        return $payload['after'];
    }

    private function encodeListContinuation(string $after, string $queryIdentity, string $scopeIdentity): string
    {
        $payload = [
            'version' => 1,
            'query' => $queryIdentity,
            'scope' => $scopeIdentity,
            'after' => $after,
        ];
        $payload['signature'] = hash_hmac(
            'sha256',
            $this->canonicalJson($payload),
            (string) $this->recordListCursorKey,
        );
        $encoded = base64_encode($this->canonicalJson($payload));

        return rtrim(strtr($encoded, '+/', '-_'), '=');
    }

    /** @return array<string, mixed> */
    private function decodeObject(string $json, string $reason): array
    {
        return $this->normalizer->decodeObject($json, $reason);
    }

    /** @param array<string, mixed> $payload */
    private function emit(string $eventType, string $actor, string $subject, string $correlationId, array $payload): void
    {
        $this->securityEvents->emit(new StorageSecurityEvent(
            'version',
            $eventType,
            $actor,
            $subject,
            $correlationId,
            $payload,
        ));
    }

    private function emitRecord(string $eventType, StorageRecordVersion $record, string $actor, string $correlationId, ?string $reason = null): void
    {
        $this->securityEvents->emit($this->recordEvent($eventType, $record, $actor, $correlationId, $reason));
    }

    private function recordEvent(string $eventType, StorageRecordVersion $record, string $actor, string $correlationId, ?string $reason = null): StorageSecurityEvent
    {
        $payload = [
            'schema_id' => $record->ref->schemaId,
            'schema_version' => $record->schema->version,
            'record_id' => $record->ref->recordId,
            'record_revision' => $record->ref->revision,
            'operation' => $record->operation,
            'field_count' => count($record->values),
        ];
        if ($reason !== null) {
            $payload['reason'] = $reason;
        }

        return new StorageSecurityEvent('version', $eventType, $actor, 'storage-record:' . $record->ref->recordId, $correlationId, $payload);
    }

    /**
     * Why a change is made, as a person gave it: trimmed, 1–500 characters, no control character but a line break.
     * Null stays null (no reason given).
     */
    private function changeReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }
        $reason = trim(str_replace("\r\n", "\n", $reason));
        if ($reason === ''
            || preg_match('//u', $reason) !== 1
            || mb_strlen($reason, 'UTF-8') > self::CHANGE_REASON_MAX
            || preg_match('/[^\P{Cc}\n]/u', $reason) === 1) {
            throw new StorageRejected('storage_record_reason_invalid');
        }

        return $reason;
    }

    /**
     * A schema whose definition says `reason_required` refuses a change without a reason
     * (storage_record_reason_required), whoever writes and whatever package is installed. The schema version the
     * write names is read; the write checks later that it is the current one.
     */
    private function assertReasonGiven(StorageSchemaVersionRef $schema, ?string $reason): void
    {
        if ($reason === null && $this->loadSchemaVersion($schema, null)->reasonRequired) {
            throw new StorageRejected('storage_record_reason_required');
        }
    }

    /**
     * The site's data rules before a record is written (SiteDataReadOnly, its message the reason code): a removed
     * addon's storage, a function the licence does not hold, the plan's `storage.records` limit. The workbench scope
     * is the one the values carry.
     *
     * @param array<array-key, mixed> $values
     */
    private function assertDataWrite(StorageSchemaVersionRef $schema, #[\SensitiveParameter] array $values, string $operation): void
    {
        if ($this->dataWrites === null) {
            return;
        }
        $scope = $values['larena_scope_ref'] ?? null;
        $this->dataWrites->assertRecord(is_string($scope) ? $scope : null, $schema->schemaId, $operation);
    }

    private function assertActor(string $actor): void
    {
        if (trim($actor) === '' || strlen($actor) > 191) {
            throw new InvalidArgumentException('storage_actor_invalid');
        }
    }

    private function assertOwnerRef(string $ownerRef): void
    {
        if (preg_match('/^[a-z][a-z0-9_.:-]{1,190}$/', $ownerRef) !== 1) {
            throw new InvalidArgumentException('storage_owner_ref_invalid');
        }
    }

    private function assertSchemaId(string $schemaId): void
    {
        if (preg_match('/^[a-z][a-z0-9_.:-]{1,119}$/', $schemaId) !== 1) {
            throw new InvalidArgumentException('storage_schema_id_invalid');
        }
    }

    /** @param array<string, mixed> $definition */
    private function safeSchemaId(array $definition): string
    {
        $schemaId = is_string($definition['schema_id'] ?? null) ? trim($definition['schema_id']) : '';

        return preg_match('/^[a-z][a-z0-9_.:-]{1,119}$/', $schemaId) === 1 ? $schemaId : 'unknown';
    }

    private function correlationId(?string $correlationId, string $prefix): string
    {
        if ($correlationId === null) {
            return $prefix . '-' . bin2hex(random_bytes(12));
        }
        if (trim($correlationId) === '' || strlen($correlationId) > 191) {
            throw new InvalidArgumentException('storage_correlation_id_invalid');
        }

        return $prefix . '-' . hash('sha256', $correlationId);
    }

    /** The correlation id a record version written under $correlationId carries (a SitePack discard finds its own by it). */
    public static function recordCorrelationId(string $correlationId): string
    {
        return 'storage-record-' . hash('sha256', $correlationId);
    }

    private function timestamp(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * A reference to a package's schema (`target_schema_id`) that a write sets or changes names a record of a schema the
     * writer may read, whoever writes (security review of 1.7.91): it holds `storage.record.read`, and a person limited
     * by a short token reaches the schema. Asked before the target is looked at and refused exactly as a target that is
     * not there (the same rule, no detail), so a writer who may not read the schema learns nothing of what it holds —
     * neither whether a record is there, nor whether it is archived or of another owner.
     *
     * @param array<string, mixed>|null $previous
     * @param array<string, mixed> $next
     * @throws StorageValuesRejected
     */
    private function assertReferencesReachable(StorageSchemaVersion $schema, string $actor, ?array $previous, #[\SensitiveParameter] array $next): void
    {
        $reads = null;
        foreach ($schema->fields as $field) {
            $target = ($field['type'] ?? null) === 'record' ? ($field['constraints']['target_schema_id'] ?? null) : null;
            $key = (string) $field['key'];
            $value = $next[$key] ?? null;
            if (!is_string($target) || !is_string($value) || $value === '' || ($previous[$key] ?? null) === $value) {
                continue;
            }
            if (!($reads ??= $this->mayReadRecords($actor)) || !$this->shortTokenSchemas->reaches($actor, $target)) {
                throw new StorageValuesRejected([['field' => $key, 'rule' => RecordWriteRules::REFERENCE_UNAVAILABLE, 'detail' => null]]);
            }
        }
    }

    /** Whether the actor holds `storage.record.read`: asked as every read of a record asks it (readVersion()). */
    private function mayReadRecords(string $actor): bool
    {
        try {
            $this->authorizer->assertAllowed($actor, 'storage.record.read');
        } catch (AccessMutationRejected) {
            return false;
        }

        return true;
    }

    private function canonicalJson(mixed $value): string
    {
        return $this->normalizer->canonicalJson($value);
    }

    // A connection that cannot describe its schema is treated as having every
    // table, so a check it cannot run never turns into a skipped one.
    private function tableExists(string $table): bool
    {
        return !$this->database instanceof Connection || $this->database->getSchemaBuilder()->hasTable($table);
    }

    /** The host's check of the page documents a write keeps (CompositionWriteCheck), when one is bound. */
    private function compositionCheck(): ?CompositionWriteCheck
    {
        if ($this->compositionWrites === null) {
            return null;
        }
        $check = ($this->compositionWrites)();

        return $check instanceof CompositionWriteCheck ? $check : null;
    }

    /**
     * The keys of the schema's `composition` fields, whose values are page documents by language.
     *
     * @return list<string>
     */
    private static function compositionFields(StorageSchemaVersion $schema): array
    {
        $keys = [];
        foreach ($schema->fields as $field) {
            if (($field['type'] ?? null) === 'composition' && is_string($field['key'] ?? null)) {
                $keys[] = $field['key'];
            }
        }

        return $keys;
    }

    /**
     * Every page document the write changes is asked of the host (CompositionWriteCheck), each language on its own; a
     * language the write leaves as it was is not asked, so a write that does not touch the document goes as before.
     * A refusal refuses the write: the fields with what their writer may not keep (`source_not_allowed`). A check that
     * is also a CompositionWriteCanonical puts each such document in the host's form first; each field it changed is
     * then held to its type again (a document's nodes and bytes, the field's constraints) and the values to the record's
     * size cap.
     *
     * @param array<string, mixed> $previous the values before the write (none for a new record)
     * @param array<string, mixed> $next the values as they would be kept
     * @return array<string, mixed> the values as they are kept
     */
    private function keptCompositions(StorageSchemaVersion $schema, string $actor, array $previous, array $next): array
    {
        if ($this->compositionWrites === null) {
            return $next;
        }
        /** @var array<string, true> $formed the fields the host's form changed */
        $formed = [];
        // The check is resolved at the first document the write changes: a write that changes none builds nothing.
        $check = null;
        $violations = [];
        foreach (self::compositionFields($schema) as $key) {
            $documents = $next[$key] ?? null;
            if (!is_array($documents)) {
                continue;
            }
            $kept = is_array($previous[$key] ?? null) ? $previous[$key] : [];
            foreach ($documents as $language => $document) {
                if (!is_array($document) || (array_key_exists($language, $kept) && $this->canonicalJson($kept[$language]) === $this->canonicalJson($document))) {
                    continue;
                }
                $check ??= $this->compositionCheck() ?? false;
                if ($check === false) {
                    return $next;
                }
                if ($check instanceof CompositionWriteCanonical) {
                    $formedDocument = $check->canonical($actor, (string) $language, $document);
                    if ($formedDocument !== $document) {
                        $document = $formedDocument;
                        $next[$key][$language] = $document;
                        $formed[$key] = true;
                    }
                }
                foreach ($check->refusals($actor, (string) $language, $document, $kept) as $entry) {
                    $code = is_string($entry['code'] ?? null) ? $entry['code'] : null;
                    $violations[] = ['field' => $key, 'rule' => StorageValuesRejected::SOURCE_NOT_ALLOWED,
                        'detail' => $code !== null && preg_match('/\A[a-z][a-z0-9_-]{0,79}\z/D', $code) === 1 ? $code : null];
                    break 2;
                }
            }
        }
        if ($violations !== []) {
            throw new StorageValuesRejected($violations);
        }
        // The host's form is a little longer: each field it changed is held to its type again (a document's nodes and
        // bytes, the field's own constraints), as the write held it, then the values to the record's cap.
        foreach ($schema->fields as $field) {
            $key = $field['key'] ?? null;
            if (!is_string($key) || !isset($formed[$key])) {
                continue;
            }
            $result = $this->propertyTypes->normalizeAndValidate('composition', (int) ($field['type_version'] ?? 1), $next[$key],
                is_array($field['constraints'] ?? null) ? $field['constraints'] : []);
            if (!$result->canBePersistedByOwner()) {
                throw new StorageValuesRejected([['field' => $key, 'rule' => StorageValuesRejected::FIELD_INVALID, 'detail' => $result->errors[0] ?? null]]);
            }
        }
        if ($formed !== [] && strlen($this->canonicalJson($next)) > DatabaseStorageWorkbench::MAX_VALUES_BYTES) {
            throw new StorageRejected('storage_workbench_record_values_too_large');
        }

        return $next;
    }
}
