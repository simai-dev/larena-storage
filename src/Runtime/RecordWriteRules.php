<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Exceptions\DatabaseFailure;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageRuleViolations;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\SitePage\SitePageSpaces;
use stdClass;

/**
 * The one place a record write asks whether it may happen at all (larena-specs: storage write rules in the schema,
 * 2026-12-08, «Состав 0»). The four writers of the records — a record's version (VersionedStorage), its translations
 * (DatabaseLocalizedValues), its publication (DatabasePublicationLifecycle) and its place in the tree
 * (DatabaseRecordRelations) — ask it, and so do the admin's file upload, the document editor and the SitePack import's
 * own tree edge; nothing else asks SitePageSpaces::whyNotWritable(). The closed list of the writes past it is
 * tests/Unit/RecordTablesWritersTest.php.
 *
 * Two rules today, each a refusal of the write as a whole (a reason code, StorageRejected; REST answers 409):
 * - an archived space takes no write (SitePageSpaces::ARCHIVED, storage_record_space_archived);
 * - an archived record — its current version was written by the operation `delete` — takes no change, in every schema,
 *   but its restore (owner decision В-1 а, 2026-12-08: storage_record_archived). Purging it and pruning its history
 *   are not changes of it.
 *
 * What a value is, «an empty value is no value» among it, is the schema's normalization
 * (SchemaDefinitionNormalizer::normalizeValues()), which every one of these writes goes through.
 *
 * The rules a schema declares («Состав 1»: larena-specs docs/architecture/storage-write-rules-in-schema-design-2026-12-08.md
 * §2, §5), asked by VersionedStorage in the transaction of every version it writes, whoever writes. Each refusal names
 * the fields (StorageValuesRejected, REST 422), never a value:
 * - `create_only` — the value is set when the record is created and no later write changes it, to another value or to
 *   none (storage_record_create_only). A write that does not send the field keeps it (owner decision В-8 в).
 * - `required_on_create` — a new record has a value in the field, and no later write leaves the field without one: it
 *   is replaced, never erased (storage_record_required_on_create). A write that does not send the field keeps it, as
 *   `create_only`; one that sends it empty is refused. A record without the value (it was there before the rule) is
 *   written as any other and stays without it until a write fills the field. A field translated is held in each
 *   language it shows a value in (DatabaseLocalizedValues). The one write that may leave a new record without it is a
 *   package's transfer of its own records (transfers()).
 * - `unique` / `uniques` — one record of the schema holds a value (a set of values): its key is a row of
 *   larena_storage_record_keys under a unique index of the database, so of two writes at once one wins and the other is
 *   refused (storage_record_unique_taken). A record without the value holds no key; an archived one holds its key
 *   unless the rule says `archived: frees` (owner decision В-2 в).
 * - `primary` — at most one record of a group has the flag (owner decision В-3 а), kept the same way
 *   (storage_record_primary_taken); an archived record is no group's main one.
 * - a reference (a `record` field): the record it names is in the target structure, in the record's scope, and not
 *   archived (storage_record_reference_target_unavailable), asked when the value changes; with `target_same` the
 *   target holds the same values in the fields named (storage_record_reference_target_foreign: a contact names a legal
 *   entity of its own client). A field named by a `target_same` is the record's owner: while the record it names is
 *   archived, the record takes no write but its archiving (storage_record_owner_archived), owner decision В-7 б.
 *   A reference is checked together with the write: the records named are locked for share until its transaction ends.
 *   The target is a storage of the section (`target_structure_id`) or a package's schema (`target_schema_id`,
 *   Servers' request 2026-12-12): the same schema or one of the same owner package, asked when a schema version is
 *   written (assertSchemaTargets(), storage_schema_record_target_invalid). A record a package schema's reference names
 *   is never purged (referencedFromSchemas(), storage_record_purge_referenced), as a section's.
 * An import of a record's history (VersionedStorage::importRecord()) keeps the keys; its references are the
 * importer's to map (a SitePack names records it writes later in the same run).
 */
final class RecordWriteRules
{
    /** Why a write is refused: the record is archived; only its restore writes it. */
    public const ARCHIVED_RECORD = 'storage_record_archived';

    /** The operation a version that archives its record is written by. */
    public const ARCHIVING_OPERATION = 'delete';

    /** The keys of the records: one row per record and rule it holds a key of, under a unique index. */
    public const KEYS = 'larena_storage_record_keys';

    /** The rule key of a schema's `primary` (a `uniques` key is [a-z][a-z0-9_]*, so it never is this). */
    public const PRIMARY_RULE = ':primary';

    public const CREATE_ONLY = 'create_only';
    public const REQUIRED_ON_CREATE = 'required_on_create';
    public const UNIQUE_TAKEN = 'unique_taken';
    public const PRIMARY_TAKEN = 'primary_taken';
    public const REFERENCE_UNAVAILABLE = 'reference_target_unavailable';
    public const REFERENCE_FOREIGN = 'reference_target_foreign';
    public const OWNER_ARCHIVED = 'owner_archived';

    /** Why a write of a schema with keys is refused when the keys table is not installed. */
    public const KEYS_UNAVAILABLE = 'storage_record_keys_unavailable';

    /** The reason codes of the refusals of the schema's rules, said to a person in the site pages' words. */
    public const REFUSALS = [
        'storage_record_' . self::CREATE_ONLY,
        'storage_record_' . self::REQUIRED_ON_CREATE,
        'storage_record_' . self::UNIQUE_TAKEN,
        'storage_record_' . self::PRIMARY_TAKEN,
        'storage_record_' . self::REFERENCE_UNAVAILABLE,
        'storage_record_' . self::REFERENCE_FOREIGN,
        'storage_record_' . self::OWNER_ARCHIVED,
        StorageRuleViolations::REASON,
    ];

    /** How many records of each broken rule a refusal names. */
    public const REPORT_SAMPLE = 10;

    private const STRUCTURES = 'larena_storage_workbench_structures';

    /** Why a schema version is refused whose reference names a package's schema it may not name. */
    public const SCHEMA_TARGET_INVALID = 'storage_schema_record_target_invalid';

    /** How many current records of a referencing schema one page of the look for references reads. */
    private const REFERENCED_PAGE = 1000;

    /** Up to how many purged records the look for references is one query naming them. */
    private const REFERENCED_FEW = 100;
    private const SCOPE_FIELD = 'larena_scope_ref';

    private ?bool $keysInstalled = null;
    private ?bool $structuresInstalled = null;

    /**
     * @param (Closure(string, string...): ?string)|null $place why the records of a schema lie where nothing is
     *        written (a reason code), null when they do not: the site's spaces (forSpaces()); null takes every place
     * @param (Closure(StorageSchemaVersion): bool)|null $transfer whether the console command the schema's package named
     *        for its transfer runs now (PackageSchemaTransfers, transfers()); null is none
     */
    public function __construct(private readonly ?Closure $place = null, private readonly ?Closure $transfer = null)
    {
    }

    /**
     * The rules over the site's spaces, made at each write so a space archived or restored a moment ago is already
     * counted (SitePageSpaces::whyNotWritable(), asked here and nowhere else).
     *
     * @param Closure(): SitePageSpaces $spaces
     * @param (Closure(StorageSchemaVersion): bool)|null $transfer as the constructor's
     */
    public static function forSpaces(Closure $spaces, ?Closure $transfer = null): self
    {
        return new self(static fn (string $schemaId, string ...$recordIds): ?string => $spaces()->whyNotWritable($schemaId, ...$recordIds), $transfer);
    }

    /**
     * Whether an import of a record (VersionedStorage::importRecord()) is a package's transfer of its own records, which
     * may bring one without its `required_on_create` values: the console command the package named for the schema runs
     * (PackageSchemaTransfers), and the schema is no people's storage. Nothing a caller sends, and no right it holds,
     * makes it one.
     */
    public function transfers(StorageSchemaVersion $schema): bool
    {
        return $schema->ownerPackage !== StoragePackageSchemas::PEOPLE_STORAGES_OWNER && $this->transfer !== null && ($this->transfer)($schema);
    }

    /**
     * Why the records of a schema take no write now (a reason code), null when they do. With no record named the
     * schema's own place is asked (a new record of a storage a page gives out).
     */
    public function whyNotWritable(string $schemaId, string ...$recordIds): ?string
    {
        return $this->place === null ? null : ($this->place)($schemaId, ...$recordIds);
    }

    /**
     * Refuses the write as a whole (StorageRejected with the reason code) when the records take none now.
     *
     * @throws StorageRejected
     */
    public function assertWritable(string $schemaId, string ...$recordIds): void
    {
        $why = $this->whyNotWritable($schemaId, ...$recordIds);
        if ($why !== null) {
            throw new StorageRejected($why);
        }
    }

    /**
     * Why a change of a record is refused for what the record is now, null when it is not: the operation its current
     * version was written by, and the one that would write the next (`update`, `delete`, `restore`, a translation's
     * `translate`, …). An archived record takes only its restore.
     */
    public function whyNotChangeable(?string $currentOperation, string $operation): ?string
    {
        return $currentOperation === self::ARCHIVING_OPERATION && $operation !== 'restore' ? self::ARCHIVED_RECORD : null;
    }

    /**
     * Refuses a change of an archived record (StorageRejected storage_record_archived), asked in the write's transaction
     * once the record's head is read.
     *
     * @throws StorageRejected
     */
    public function assertChangeable(?string $currentOperation, string $operation): void
    {
        $why = $this->whyNotChangeable($currentOperation, $operation);
        if ($why !== null) {
            throw new StorageRejected($why);
        }
    }

    /**
     * Whether the schema declares a rule asked of its record values: create_only, required_on_create, a key, or a
     * reference to check.
     */
    public static function governs(StorageSchemaVersion $schema): bool
    {
        if ($schema->rules !== []) {
            return true;
        }
        foreach ($schema->fields as $field) {
            if (($field['type'] ?? null) === 'record' || ($field['create_only'] ?? false) === true
                || ($field[self::REQUIRED_ON_CREATE] ?? false) === true || ($field['unique'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The values a change writes: a `create_only` or `required_on_create` field the write does not send keeps its value
     * (owner decision В-8 в).
     *
     * @param array<string, mixed> $previous the record's current values
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    public static function keptValues(StorageSchemaVersion $schema, array $previous, #[\SensitiveParameter] array $values): array
    {
        foreach ($schema->fields as $field) {
            $key = (string) $field['key'];
            if (self::isKept($field)
                && !array_key_exists($key, $values) && array_key_exists($key, $previous)) {
                $values[$key] = $previous[$key];
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $field */
    private static function isKept(array $field): bool
    {
        return ($field['create_only'] ?? false) === true || ($field[self::REQUIRED_ON_CREATE] ?? false) === true;
    }

    /**
     * The `required_on_create` fields of a schema's fields.
     *
     * @param array<array-key, array<string, mixed>> $fields
     * @return list<string>
     */
    public static function requiredOnCreate(array $fields): array
    {
        $keys = [];
        foreach ($fields as $field) {
            if (($field[self::REQUIRED_ON_CREATE] ?? false) === true) {
                $keys[] = (string) $field['key'];
            }
        }

        return $keys;
    }

    /**
     * The fields a write must leave with a value (SchemaDefinitionNormalizer::normalizeValues() refuses it otherwise):
     * every `required_on_create` field of a new record, those that have one now of a record there is.
     *
     * @param array<string, mixed>|null $previous the record's current values as stored; null for a new record
     * @return list<string>
     */
    public static function mustHold(StorageSchemaVersion $schema, ?array $previous): array
    {
        return array_values(array_filter(self::requiredOnCreate($schema->fields),
            static fn (string $key): bool => $previous === null || !SchemaDefinitionNormalizer::isEmptyValue($previous[$key] ?? null)));
    }

    /**
     * Refuses a change of a `create_only` field (to another value or to none), the values normalized as stored.
     *
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $next
     * @throws StorageValuesRejected
     */
    public static function assertCreateOnly(StorageSchemaVersion $schema, array $previous, #[\SensitiveParameter] array $next): void
    {
        $violations = [];
        foreach ($schema->fields as $field) {
            $key = (string) $field['key'];
            if (($field['create_only'] ?? false) === true && ($previous[$key] ?? null) !== ($next[$key] ?? null)) {
                $violations[] = ['field' => $key, 'rule' => self::CREATE_ONLY, 'detail' => null];
            }
        }
        if ($violations !== []) {
            throw new StorageValuesRejected($violations);
        }
    }

    /**
     * The key rules of a schema: a field's `unique` (named by the field), each of `uniques`, and `primary`.
     *
     * @return list<array{key: string, kind: string, fields: list<string>, frees: bool, flag: ?string}>
     */
    public static function keyRules(StorageSchemaVersion $schema): array
    {
        $rules = [];
        foreach ($schema->fields as $field) {
            if (($field['unique'] ?? false) === true) {
                $rules[] = ['key' => (string) $field['key'], 'kind' => 'unique', 'fields' => [(string) $field['key']], 'frees' => false, 'flag' => null];
            }
        }
        foreach ($schema->rules['uniques'] ?? [] as $rule) {
            $rules[] = ['key' => $rule['key'], 'kind' => 'unique', 'fields' => $rule['fields'], 'frees' => ($rule['archived'] ?? 'holds') === 'frees', 'flag' => null];
        }
        if (isset($schema->rules['primary'])) {
            $rules[] = ['key' => self::PRIMARY_RULE, 'kind' => 'primary', 'fields' => $schema->rules['primary']['group'] ?? [],
                'frees' => true, 'flag' => $schema->rules['primary']['field']];
        }

        return $rules;
    }

    /**
     * The keys a record holds with these values: rule key => key hash. A unique key needs every field of its rule to
     * have a value; a main record's key is its group's values, held only while its flag is on. An archived record
     * holds the keys of the rules that keep them (`archived: holds`, the default) and no main record's key.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    public static function keysOf(StorageSchemaVersion $schema, #[\SensitiveParameter] array $values, bool $archived): array
    {
        $keys = [];
        foreach (self::keyRules($schema) as $rule) {
            if ($archived && $rule['frees']) {
                continue;
            }
            if ($rule['flag'] !== null && ($values[$rule['flag']] ?? null) !== true) {
                continue;
            }
            $parts = [];
            foreach ($rule['fields'] as $field) {
                $value = $values[$field] ?? null;
                if ($rule['flag'] === null && $value === null) {
                    continue 2;
                }
                $parts[] = $value;
            }
            $keys[$rule['key']] = hash('sha256', json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        }

        return $keys;
    }

    /**
     * Brings the record's keys from what it held to what it holds now, in the write's transaction: unchanged keys are
     * not touched (an update that changes no rule's field costs nothing). A key another record holds refuses the write
     * (storage_record_unique_taken, storage_record_primary_taken), also when two writes race: the database's unique
     * index lets one of them in.
     *
     * @param array<string, string>|null $before null for a new record
     * @param array<string, string> $after
     * @throws StorageValuesRejected
     */
    public function writeKeys(ConnectionInterface $database, StorageSchemaVersion $schema, string $recordId, ?array $before, array $after): void
    {
        if (self::keyRules($schema) === [] && ($before ?? []) === []) {
            return;
        }
        $this->assertKeysInstalled($database);
        $schemaId = $schema->ref->schemaId;
        $stale = [];
        foreach ($before ?? [] as $rule => $hash) {
            if (($after[$rule] ?? null) !== $hash) {
                $stale[] = $rule;
            }
        }
        if ($stale !== []) {
            $database->table(self::KEYS)->where('schema_id', $schemaId)->where('record_id', $recordId)->whereIn('rule_key', $stale)->delete();
        }
        $rules = [];
        foreach (self::keyRules($schema) as $rule) {
            $rules[$rule['key']] = $rule;
        }
        foreach ($after as $rule => $hash) {
            if (($before[$rule] ?? null) === $hash) {
                continue;
            }
            // The insert is the check: no read before it that a write at the same moment could also pass.
            try {
                $database->table(self::KEYS)->insert(['schema_id' => $schemaId, 'rule_key' => $rule, 'key_hash' => $hash, 'record_id' => $recordId]);
            } catch (QueryException $exception) {
                if (!DatabaseFailure::isUnique($exception)) {
                    throw $exception;
                }
                $holder = $database->table(self::KEYS)->where('schema_id', $schemaId)->where('rule_key', $rule)->where('key_hash', $hash)->value('record_id');
                if ($holder !== null && (string) $holder === $recordId) {
                    continue;
                }
                $taken = $rules[$rule] ?? ['kind' => 'unique', 'fields' => [], 'flag' => null];
                $fields = $taken['flag'] !== null ? [$taken['flag']] : $taken['fields'];
                throw new StorageValuesRejected(array_map(static fn (string $field): array => [
                    'field' => $field,
                    'rule' => $taken['kind'] === 'primary' ? self::PRIMARY_TAKEN : self::UNIQUE_TAKEN,
                    'detail' => $rule === self::PRIMARY_RULE ? null : $rule,
                ], $fields === [] ? [$rule] : $fields));
            }
        }
    }

    /**
     * Removes every key of the records (a purge, an import discarded), in the caller's transaction.
     *
     * @param list<string> $recordIds
     */
    public static function forgetKeys(ConnectionInterface $database, string $schemaId, array $recordIds): void
    {
        if ($recordIds !== [] && self::keysTable($database)) {
            $database->table(self::KEYS)->where('schema_id', $schemaId)->whereIn('record_id', $recordIds)->delete();
        }
    }

    /**
     * The records breaking the schema's key rules, per rule: how many keys more than one record holds, how many
     * records, and the first records (REPORT_SAMPLE). Empty when every rule holds (owner decision В-5: a rule is
     * switched on only over clean data, the refusal says where it is broken).
     *
     * @param iterable<array{record_id: string, values: array<string, mixed>, archived: bool}> $records
     * @return list<array{rule: string, kind: string, fields: list<string>, keys: int, records: int, sample: list<string>}>
     */
    public static function violations(StorageSchemaVersion $schema, iterable $records): array
    {
        return self::scan($schema, $records)['violations'];
    }

    /**
     * Rebuilds the schema's keys from its records (a rule switched on or changed, a migration that touches a rule's
     * field), in the caller's transaction, which holds the schema row for update so no record is written meanwhile.
     * Refused with the report when records break a rule (StorageRuleViolations storage_schema_rule_violated); nothing
     * is written then.
     *
     * @param iterable<array{record_id: string, values: array<string, mixed>, archived: bool}> $records
     * @throws StorageRuleViolations
     */
    public function rebuildKeys(ConnectionInterface $database, StorageSchemaVersion $schema, iterable $records): void
    {
        $rules = self::keyRules($schema);
        if ($rules === [] && !self::keysTable($database)) {
            return;
        }
        $scan = self::scan($schema, $records);
        if ($scan['violations'] !== []) {
            throw new StorageRuleViolations($scan['violations']);
        }
        $this->assertKeysInstalled($database);
        $schemaId = $schema->ref->schemaId;
        $database->table(self::KEYS)->where('schema_id', $schemaId)->delete();
        foreach (array_chunk($scan['rows'], 500) as $chunk) {
            $database->table(self::KEYS)->insert(array_map(static fn (array $row): array => ['schema_id' => $schemaId] + $row, $chunk));
        }
    }

    /**
     * Whether the key rules or the fields they are over differ between two versions of a schema: the keys are rebuilt.
     */
    public static function keysChange(StorageSchemaVersion $from, StorageSchemaVersion $to): bool
    {
        $signature = static function (StorageSchemaVersion $schema): string {
            $rules = self::keyRules($schema);
            $fields = [];
            foreach ($schema->fields as $field) {
                $fields[(string) $field['key']] = [$field['type'] ?? null, $field['type_version'] ?? null, $field['constraints'] ?? null];
            }
            $over = [];
            foreach ($rules as $rule) {
                foreach (array_merge($rule['fields'], $rule['flag'] === null ? [] : [$rule['flag']]) as $key) {
                    $over[$key] = $fields[$key] ?? null;
                }
            }
            ksort($over);

            return json_encode([$rules, $over], JSON_THROW_ON_ERROR);
        };

        return $signature($from) !== $signature($to);
    }

    /**
     * The current version of every record of a schema, in chunks ordered by id: its values (converted by $convert from
     * the schema version it was written under, when given) and whether it is archived.
     *
     * @param (Closure(int, array<string, mixed>): array<string, mixed>)|null $convert
     * @return Generator<int, array{record_id: string, values: array<string, mixed>, archived: bool}>
     */
    public static function currentRecords(ConnectionInterface $database, string $schemaId, ?Closure $convert = null): Generator
    {
        $after = '';
        do {
            $rows = $database->table('larena_storage_records as heads')
                ->join('larena_storage_record_versions as versions', static function ($join): void {
                    $join->on('versions.schema_id', '=', 'heads.schema_id')
                        ->on('versions.record_id', '=', 'heads.record_id')
                        ->on('versions.revision', '=', 'heads.current_revision');
                })
                ->where('heads.schema_id', $schemaId)
                ->where('heads.record_id', '>', $after)
                ->orderBy('heads.record_id')
                ->limit(500)
                ->get(['heads.record_id', 'versions.schema_version', 'versions.values_json', 'versions.operation'])
                ->all();
            foreach ($rows as $row) {
                $after = (string) $row->record_id;
                $values = json_decode((string) $row->values_json, true, 512, JSON_THROW_ON_ERROR);
                $values = is_array($values) ? $values : [];
                yield [
                    'record_id' => $after,
                    'values' => $convert === null ? $values : $convert((int) $row->schema_version, $values),
                    'archived' => (string) $row->operation === self::ARCHIVING_OPERATION,
                ];
            }
        } while (count($rows) === 500);
    }

    /**
     * Refuses a write whose references break the rules (see the class): asked after the values are normalized, before
     * anything is written. $previous is null for a new record. Archiving asks nothing: it may always happen.
     *
     * @param array<string, mixed>|null $previous
     * @param array<string, mixed> $next
     * @throws StorageValuesRejected
     */
    public function assertReferences(ConnectionInterface $database, StorageSchemaVersion $schema, ?array $previous, #[\SensitiveParameter] array $next, string $operation): void
    {
        if ($operation === self::ARCHIVING_OPERATION) {
            return;
        }
        $references = self::referencesChecked($schema->fields, $previous, $next);
        if ($references === []) {
            return;
        }
        $scope = is_string($next[self::SCOPE_FIELD] ?? null) ? $next[self::SCOPE_FIELD] : null;
        $targets = $this->referenceTargets($database, $references, $scope);
        $violations = [];
        foreach ($references as $index => ['key' => $key, 'changed' => $changed, 'field' => $field]) {
            $target = $targets[$index];
            if ($target === null || ($target['archived'] && $changed)) {
                $violations[] = ['field' => $key, 'rule' => self::REFERENCE_UNAVAILABLE, 'detail' => null];
                continue;
            }
            if ($target['archived']) {
                $violations[] = ['field' => $key, 'rule' => self::OWNER_ARCHIVED, 'detail' => null];
                continue;
            }
            if ($changed) {
                foreach ($field['target_same'] ?? [] as $other) {
                    if (($target['values'][$other] ?? null) !== ($next[$other] ?? null)) {
                        $violations[] = ['field' => $key, 'rule' => self::REFERENCE_FOREIGN, 'detail' => (string) $other];
                        continue 2;
                    }
                }
            }
        }
        if ($violations !== []) {
            throw new StorageValuesRejected($violations);
        }
    }

    /**
     * The references a write asks about: those it sets or changes, those whose `target_same` fields it changes, and the
     * record's owner (a field named by a `target_same`).
     *
     * @param array<array-key, array<string, mixed>> $fields the schema's
     * @param array<array-key, mixed>|null $previous
     * @param array<array-key, mixed> $next
     * @return list<array{key: string, value: string, changed: bool, field: array<string, mixed>}>
     */
    private static function referencesChecked(array $fields, ?array $previous, #[\SensitiveParameter] array $next): array
    {
        $owners = self::ownerFields($fields);
        $checked = [];
        foreach ($fields as $field) {
            $key = (string) $field['key'];
            $value = $next[$key] ?? null;
            if (!self::isReference($field) || !is_string($value) || $value === '') {
                continue;
            }
            $changed = $previous === null || ($previous[$key] ?? null) !== $value;
            foreach ($field['target_same'] ?? [] as $other) {
                $changed = $changed || ($previous[$other] ?? null) !== ($next[$other] ?? null);
            }
            if ($changed || isset($owners[$key])) {
                $checked[] = ['key' => $key, 'value' => $value, 'changed' => $changed, 'field' => $field];
            }
        }

        return $checked;
    }

    /** @param array<string, mixed> $field */
    private static function isReference(array $field): bool
    {
        return ($field['type'] ?? null) === 'record' && ($field['encrypted'] ?? false) !== true;
    }

    /**
     * The fields named by a `target_same`: each holds the record's owner.
     *
     * @param array<array-key, array<string, mixed>> $fields
     * @return array<string, true>
     */
    private static function ownerFields(array $fields): array
    {
        $owners = [];
        foreach ($fields as $field) {
            foreach ($field['target_same'] ?? [] as $same) {
                $owners[(string) $same] = true;
            }
        }

        return $owners;
    }

    /**
     * Whether a write of these values may ask about a reference at all, told without a query: it sends one, or keeps one
     * it does not send (keptValues()). $values null: the record's own are written again (a restore), so its owner is asked.
     *
     * @param array<array-key, array<string, mixed>> $fields
     * @param array<array-key, mixed>|null $values
     */
    public static function mayAskReferences(array $fields, #[\SensitiveParameter] ?array $values): bool
    {
        $owners = $values === null ? self::ownerFields($fields) : [];
        foreach ($fields as $field) {
            if (!self::isReference($field)) {
                continue;
            }
            $key = (string) $field['key'];
            if ($values === null ? isset($owners[$key]) : (array_key_exists($key, $values) ? is_string($values[$key]) && $values[$key] !== '' : self::isKept($field))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The records a change will ask about and that are locked before the record itself: the records of other storages,
     * and of its own those whose id is before its own. So every write goes the same way — first what a record names, then
     * the record, and within one storage by the id — and two of them wait for each other in one direction.
     *
     * @param array<array-key, mixed> $previous the values of the version changed
     * @param array<array-key, mixed>|null $values what is written, null when the same
     * @param string|null $structureId the section's structure the record is of, when it is known
     * @return list<string>
     */
    public static function targetsBefore(StorageSchemaVersion $schema, string $recordId, array $previous, #[\SensitiveParameter] ?array $values, ?string $structureId = null): array
    {
        $next = $values === null ? $previous : self::keptValues($schema, $previous, $values);
        foreach ($schema->fields as $field) {
            $key = (string) $field['key'];
            // As the reference's type normalizes it, so that a value sent in another case is not taken for a change.
            if (self::isReference($field) && is_string($next[$key] ?? null)) {
                $next[$key] = strtolower($next[$key]);
            }
        }
        $targets = [];
        foreach (self::referencesChecked($schema->fields, $previous, $next) as ['value' => $target, 'field' => $field]) {
            $own = ($field['constraints']['target_schema_id'] ?? null) === $schema->ref->schemaId
                || ($structureId !== null && ($field['constraints']['target_structure_id'] ?? null) === $structureId);
            if (self::isRecordId($target) && $target !== $recordId && (!$own || strcmp($target, $recordId) < 0)) {
                $targets[$target] = true;
            }
        }

        return array_map('strval', array_keys($targets));
    }

    /**
     * Locks the records for share until the write's transaction ends, in the order of their ids: none of them is changed
     * or archived meanwhile. SQLite has no row locks: there one write goes at a time.
     *
     * @param list<string> $recordIds
     */
    public static function lockTargets(ConnectionInterface $database, array $recordIds): void
    {
        if ($recordIds !== []) {
            self::byId($database, 'larena_storage_records', 'record_id', $recordIds)->get(['record_id']);
        }
    }

    /**
     * The rows of the records named, locked for share one after another by the primary key, whatever the size of the table
     * (a scan would lock records nobody named).
     *
     * @param list<string> $recordIds
     */
    private static function byId(ConnectionInterface $database, string $table, string $column, array $recordIds): Builder
    {
        $query = $database->table($table)->whereIn($column, $recordIds)->orderBy($column)->sharedLock();
        if ($database instanceof Connection && in_array($database->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->forceIndex('PRIMARY');
        }

        return $query;
    }

    private static function isRecordId(string $value): bool
    {
        return preg_match('/\Arecord-[0-9a-f]{32}\z/D', $value) === 1;
    }

    /**
     * The records the references name, by the references' order: whether each is archived and its values; null when it is
     * not a record of the target (in the same scope, the structure not archived).
     *
     * They are read together in one query and locked for share in the write's transaction, so what is asked of them here
     * is still so when the record is written: a change or an archiving of one waits for this write, and this write waits
     * for one that came first and reads what it wrote.
     *
     * The scope is asked of the rows read by their ids, not in the query (security review of 1.7.91: a record without a
     * scope is of no scope, so it is not the scope's either): it is a value of the record (`larena_scope_ref` in
     * values_json, of no index), and a record id is one record. A section's storage is also found by its scope.
     *
     * @param list<array{key: string, value: string, changed: bool, field: array<string, mixed>}> $references
     * @return list<array{archived: bool, values: array<string, mixed>}|null>
     */
    private function referenceTargets(ConnectionInterface $database, array $references, ?string $scope): array
    {
        $schemas = [];
        $structures = [];
        $ids = [];
        foreach ($references as $index => ['value' => $recordId, 'field' => $field]) {
            $schemas[$index] = null;
            if (!self::isRecordId($recordId)) {
                continue;
            }
            $schemaId = $field['constraints']['target_schema_id'] ?? null;
            $structureId = $field['constraints']['target_structure_id'] ?? null;
            if (is_string($schemaId)) {
                $schemas[$index] = $schemaId;
            } elseif (is_string($structureId)) {
                $structures[$structureId] ??= ['schema' => $this->targetStructureSchema($database, $structureId, $scope)];
                $schemas[$index] = $structures[$structureId]['schema'];
            }
            if ($schemas[$index] !== null) {
                $ids[$recordId] = true;
            }
        }
        $rows = [];
        if ($ids !== []) {
            $found = self::byId($database, 'larena_storage_records as heads', 'heads.record_id', array_map('strval', array_keys($ids)))
                ->join('larena_storage_record_versions as versions', static function ($join): void {
                    $join->on('versions.schema_id', '=', 'heads.schema_id')
                        ->on('versions.record_id', '=', 'heads.record_id')
                        ->on('versions.revision', '=', 'heads.current_revision');
                })
                ->get(['heads.record_id', 'heads.schema_id', 'versions.values_json', 'versions.operation']);
            foreach ($found as $row) {
                $rows[(string) $row->record_id] = $row;
            }
        }
        $targets = [];
        foreach ($references as $index => ['value' => $recordId]) {
            $targets[] = $schemas[$index] === null ? null : self::targetOf($rows[$recordId] ?? null, $schemas[$index], $scope);
        }

        return $targets;
    }

    /** The schema of a section's storage a reference names: null when it is not there, not of the scope or archived. */
    private function targetStructureSchema(ConnectionInterface $database, string $structureId, ?string $scope): ?string
    {
        if (!($this->structuresInstalled ??= $database instanceof Connection && $database->getSchemaBuilder()->hasTable(self::STRUCTURES))) {
            return null;
        }
        $structures = $database->table(self::STRUCTURES)->where('structure_id', $structureId);
        if ($scope !== null) {
            $structures->where('scope_ref', $scope);
        }
        $found = $structures->limit(2)->get(['storage_schema_id', 'archived_at'])->all();

        return count($found) === 1 && $found[0]->archived_at === null ? (string) $found[0]->storage_schema_id : null;
    }

    /** @return array{archived: bool, values: array<string, mixed>}|null */
    private static function targetOf(?stdClass $row, string $schemaId, ?string $scope): ?array
    {
        if ($row === null || (string) $row->schema_id !== $schemaId) {
            return null;
        }
        $values = json_decode((string) $row->values_json, true, 512, JSON_THROW_ON_ERROR);
        $values = is_array($values) ? $values : [];
        if ($scope !== null && ($values[self::SCOPE_FIELD] ?? null) !== $scope) {
            return null;
        }

        return ['archived' => (string) $row->operation === self::ARCHIVING_OPERATION, 'values' => $values];
    }

    /**
     * A schema version's references to packages' schemas (`target_schema_id`) name the schema itself or a schema of
     * the same owner package, registered already: a package's records never point into another package's (Servers'
     * request 2026-12-12). Asked when a schema or its next version is written, in that transaction.
     *
     * @param list<array<string, mixed>> $fields
     * @throws StorageRejected storage_schema_record_target_invalid
     */
    public static function assertSchemaTargets(ConnectionInterface $database, string $schemaId, string $ownerPackage, array $fields): void
    {
        foreach ($fields as $field) {
            $target = ($field['type'] ?? null) === 'record' ? ($field['constraints']['target_schema_id'] ?? null) : null;
            if (!is_string($target) || $target === $schemaId) {
                continue;
            }
            $owner = $database->table('larena_storage_schemas as schemas')
                ->join('larena_storage_schema_versions as versions', static function ($join): void {
                    $join->on('versions.schema_id', '=', 'schemas.schema_id')
                        ->on('versions.version', '=', 'schemas.current_version');
                })
                ->where('schemas.schema_id', $target)
                ->value('versions.owner_package');
            if (!is_string($owner) || $owner !== $ownerPackage) {
                throw new StorageRejected(self::SCHEMA_TARGET_INVALID);
            }
        }
    }

    /**
     * Whether a record of a schema's current version names one of the records through a reference to a package's
     * schema (`target_schema_id`): such a record is never purged (owner decision on record@1, 2026-10-04). References
     * from the records themselves do not hold them; an archived record's do.
     *
     * @param list<string> $recordIds
     */
    public static function referencedFromSchemas(ConnectionInterface $database, string $schemaId, array $recordIds): bool
    {
        if ($recordIds === []) {
            return false;
        }
        // A schema id and a record id hold no `%`; an `_` matching any letter only widens the look, and every row found
        // is decoded and compared exactly.
        $needle = '%"target_schema_id":' . json_encode($schemaId, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . '%';
        $sources = $database->table('larena_storage_schemas as schemas')
            ->join('larena_storage_schema_versions as versions', static function ($join): void {
                $join->on('versions.schema_id', '=', 'schemas.schema_id')
                    ->on('versions.version', '=', 'schemas.current_version');
            })
            ->where('versions.definition', 'like', $needle)
            ->get(['schemas.schema_id', 'versions.definition'])
            ->all();
        $purged = array_fill_keys($recordIds, true);
        foreach ($sources as $source) {
            $definition = json_decode((string) $source->definition, true, 512, JSON_THROW_ON_ERROR);
            $keys = [];
            foreach (is_array($definition) && is_array($definition['fields'] ?? null) ? $definition['fields'] : [] as $field) {
                if (is_array($field) && ($field['type'] ?? null) === 'record' && ($field['constraints']['target_schema_id'] ?? null) === $schemaId) {
                    $keys[] = (string) $field['key'];
                }
            }
            if ($keys === []) {
                continue;
            }
            // At most one look over the source per purge (security review of 1.7.91: a query of a hundred LIKEs per
            // hundred records made a large purge read the source again and again). A few records: one query that
            // finds the rows naming them. More: one pass over the source's current records, a page at a time, in
            // which only the rows holding a reference in one of the keys are decoded.
            if (count($recordIds) <= self::REFERENCED_FEW) {
                $rows = $database->table('larena_storage_records as heads')
                    ->join('larena_storage_record_versions as versions', static function ($join): void {
                        $join->on('versions.schema_id', '=', 'heads.schema_id')
                            ->on('versions.record_id', '=', 'heads.record_id')
                            ->on('versions.revision', '=', 'heads.current_revision');
                    })
                    ->where('heads.schema_id', (string) $source->schema_id)
                    ->where(static function ($query) use ($recordIds): void {
                        foreach ($recordIds as $recordId) {
                            $query->orWhere('versions.values_json', 'like', '%"' . $recordId . '"%');
                        }
                    })
                    ->get(['heads.record_id', 'versions.values_json'])
                    ->all();
                if (self::namesAny($rows, (string) $source->schema_id === $schemaId, $keys, $purged)) {
                    return true;
                }
                continue;
            }
            $last = '';
            do {
                $rows = $database->table('larena_storage_records as heads')
                    ->join('larena_storage_record_versions as versions', static function ($join): void {
                        $join->on('versions.schema_id', '=', 'heads.schema_id')
                            ->on('versions.record_id', '=', 'heads.record_id')
                            ->on('versions.revision', '=', 'heads.current_revision');
                    })
                    ->where('heads.schema_id', (string) $source->schema_id)
                    ->where('heads.record_id', '>', $last)
                    ->where(static function ($query) use ($keys): void {
                        foreach ($keys as $key) {
                            $query->orWhere('versions.values_json', 'like', '%' . json_encode($key, JSON_THROW_ON_ERROR) . ':"record-%');
                        }
                    })
                    ->orderBy('heads.record_id')
                    ->limit(self::REFERENCED_PAGE)
                    ->get(['heads.record_id', 'versions.values_json'])
                    ->all();
                if (self::namesAny($rows, (string) $source->schema_id === $schemaId, $keys, $purged)) {
                    return true;
                }
                $last = $rows === [] ? $last : (string) $rows[count($rows) - 1]->record_id;
            } while (count($rows) === self::REFERENCED_PAGE);
        }

        return false;
    }

    /**
     * Whether one of the rows names a purged record in one of the keys; a purged record's own references do not hold it.
     *
     * @param array<array-key, stdClass> $rows with record_id and values_json
     * @param list<string> $keys
     * @param array<string, true> $purged
     */
    private static function namesAny(array $rows, bool $sameSchema, array $keys, array $purged): bool
    {
        foreach ($rows as $row) {
            if ($sameSchema && isset($purged[(string) $row->record_id])) {
                continue;
            }
            $values = json_decode((string) $row->values_json, true, 512, JSON_THROW_ON_ERROR);
            foreach ($keys as $key) {
                if (is_array($values) && is_string($values[$key] ?? null) && isset($purged[$values[$key]])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param iterable<array{record_id: string, values: array<string, mixed>, archived: bool}> $records
     * @return array{violations: list<array{rule: string, kind: string, fields: list<string>, keys: int, records: int, sample: list<string>}>, rows: list<array{rule_key: string, key_hash: string, record_id: string}>}
     */
    private static function scan(StorageSchemaVersion $schema, iterable $records): array
    {
        $rules = [];
        foreach (self::keyRules($schema) as $rule) {
            $rules[$rule['key']] = $rule;
        }
        if ($rules === []) {
            return ['violations' => [], 'rows' => []];
        }
        /** @var array<string, array<string, list<string>>> $holders */
        $holders = [];
        foreach ($records as $record) {
            foreach (self::keysOf($schema, $record['values'], $record['archived']) as $rule => $hash) {
                $holders[$rule][$hash][] = $record['record_id'];
            }
        }
        $violations = [];
        $rows = [];
        foreach ($holders as $rule => $byHash) {
            $keys = 0;
            $broken = 0;
            $sample = [];
            foreach ($byHash as $hash => $ids) {
                $rows[] = ['rule_key' => (string) $rule, 'key_hash' => (string) $hash, 'record_id' => $ids[0]];
                if (count($ids) > 1) {
                    $keys++;
                    $broken += count($ids);
                    foreach ($ids as $id) {
                        if (count($sample) < self::REPORT_SAMPLE) {
                            $sample[] = $id;
                        }
                    }
                }
            }
            if ($keys > 0) {
                $violations[] = [
                    'rule' => (string) $rule,
                    'kind' => $rules[$rule]['kind'],
                    'fields' => $rules[$rule]['flag'] !== null ? [$rules[$rule]['flag'], ...$rules[$rule]['fields']] : $rules[$rule]['fields'],
                    'keys' => $keys,
                    'records' => $broken,
                    'sample' => $sample,
                ];
            }
        }

        return ['violations' => $violations, 'rows' => $rows];
    }

    /** Whether the keys' table is installed (a host that has not run the platform migration yet has none). */
    private static function keysTable(ConnectionInterface $database): bool
    {
        return $database instanceof Connection && $database->getSchemaBuilder()->hasTable(self::KEYS);
    }

    private function assertKeysInstalled(ConnectionInterface $database): void
    {
        $this->keysInstalled ??= self::keysTable($database);
        if (!$this->keysInstalled) {
            throw new StorageRejected(self::KEYS_UNAVAILABLE);
        }
    }
}
