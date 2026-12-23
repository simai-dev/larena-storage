<?php

declare(strict_types=1);

namespace Larena\Storage\SchemaEvolution;

use Larena\Property\Contracts\PropertyConstraintValidator;
use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Property\Enums\PropertySettingKind;
use Larena\Property\Enums\PropertyValueKind;
use Larena\Property\Runtime\PropertyTypeSettingsCatalog;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Encryption\StorageEncryptionPolicy;
use Larena\Storage\Encryption\StorageFieldEnvelope;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use Throwable;

final readonly class SchemaDefinitionNormalizer
{
    /** A write rule the definition cannot hold (normalizeWriteRules()). */
    public const RULE_INVALID = 'storage_schema_rule_invalid';

    /** The kinds of value a unique key, a main record's group or `target_same` may be made of: one value each. */
    private const KEYABLE_KINDS = [
        PropertyValueKind::String, PropertyValueKind::Integer, PropertyValueKind::Boolean, PropertyValueKind::Decimal,
        PropertyValueKind::Date, PropertyValueKind::Float, PropertyValueKind::ContentReference, PropertyValueKind::RecordReference,
    ];

    public function __construct(private PropertyTypeRegistry $propertyTypes)
    {
    }

    /**
     * @param array<string, mixed> $definition
     * @return array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>, partial_locales?: true, reason_required?: true, relations?: list<array<string, string>>, uniques?: list<array{key: string, fields: list<string>, archived?: string}>, primary?: array{field: string, group?: list<string>}}
     */
    public function normalize(array $definition, bool $validateConstraints = true): array
    {
        $definitionKeys = array_keys($definition);
        sort($definitionKeys);
        // `partial_locales` is optional and kept only when true, so every definition
        // stored before it existed normalizes, and hashes, exactly as before.
        // `reason_required` (every change of a record needs a reason, VersionedStorage::compareAndSwap()) likewise.
        // The write rules (`uniques`, `primary`, and the fields' `create_only`, `required_on_create`, `unique`, `target_same`)
        // are kept the same way: only when declared (RecordWriteRules).
        if (array_values(array_diff($definitionKeys, ['partial_locales', 'reason_required', 'relations', 'uniques', 'primary'])) !== ['fields', 'owner_package', 'schema_id']
            || (array_key_exists('partial_locales', $definition) && !is_bool($definition['partial_locales']))
            || (array_key_exists('reason_required', $definition) && !is_bool($definition['reason_required']))) {
            throw new StorageRejected('storage_schema_definition_unknown_key');
        }
        $partialLocales = ($definition['partial_locales'] ?? false) === true;
        $reasonRequired = ($definition['reason_required'] ?? false) === true;
        // The relations a schema takes part in, with their delete policy, are part of
        // the versioned schema. Kept only when declared, so older definitions hash as
        // before.
        $relations = self::normalizeRelations($definition['relations'] ?? []);
        $schemaId = is_string($definition['schema_id'] ?? null) ? trim($definition['schema_id']) : '';
        $ownerPackage = is_string($definition['owner_package'] ?? null) ? trim($definition['owner_package']) : '';
        $fields = $definition['fields'] ?? null;
        if (preg_match('/^[a-z][a-z0-9_.:-]{1,119}$/', $schemaId) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]*\/[a-z][a-z0-9_.-]*$/', $ownerPackage) !== 1
            || !is_array($fields)
            || !array_is_list($fields)
            || $fields === []) {
            throw new StorageRejected('storage_schema_definition_invalid');
        }

        $normalizedFields = [];
        $seen = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                throw new StorageRejected('storage_schema_field_invalid');
            }
            $fieldKeys = array_keys($field);
            $unknownFieldKeys = array_diff($fieldKeys, ['key', 'type', 'type_version', 'required', 'visibility', 'constraints', 'localized', 'encrypted', 'create_only', RecordWriteRules::REQUIRED_ON_CREATE, 'unique', 'target_same']);
            if ($unknownFieldKeys !== []
                || !array_key_exists('key', $field)
                || !array_key_exists('type', $field)
                || !array_key_exists('visibility', $field)) {
                throw new StorageRejected('storage_schema_field_unknown_key');
            }
            $key = is_string($field['key'] ?? null) ? trim($field['key']) : '';
            $type = is_string($field['type'] ?? null) ? trim($field['type']) : '';
            $typeVersion = $field['type_version'] ?? 1;
            $required = $field['required'] ?? false;
            $visibility = $field['visibility'] ?? null;
            $constraints = $field['constraints'] ?? [];
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1
                || isset($seen[$key])
                || !is_int($typeVersion)
                || $typeVersion < 1
                || !is_bool($required)
                || !is_string($visibility)
                || !in_array($visibility, ['public', 'protected', 'admin'], true)
                || !is_array($constraints)
                || ($constraints !== [] && array_is_list($constraints))
                || (array_key_exists('localized', $field) && !is_bool($field['localized']))
                || (array_key_exists('encrypted', $field) && !is_bool($field['encrypted']))
                || (array_key_exists('create_only', $field) && !is_bool($field['create_only']))
                || (array_key_exists(RecordWriteRules::REQUIRED_ON_CREATE, $field) && !is_bool($field[RecordWriteRules::REQUIRED_ON_CREATE]))
                || (array_key_exists('unique', $field) && !is_bool($field['unique']))
                || $this->propertyTypes->resolve($type, $typeVersion) === null) {
                throw new StorageRejected('storage_schema_field_invalid');
            }
            $encrypted = ($field['encrypted'] ?? false) === true;
            if ($encrypted) {
                // The encryption rules come before the constraints.
                StorageEncryptionPolicy::assertField(['type' => $type, 'visibility' => $visibility, 'constraints' => $constraints], $ownerPackage);
            }
            foreach ($constraints as $constraintKey => $constraintValue) {
                if (!is_string($constraintKey)) {
                    throw new StorageRejected('storage_schema_constraint_invalid');
                }
                // A constraint is scalar unless its type declares it a list: the options of a choice (a list of
                // option objects) or a list of strings (the formats a file accepts).
                $kind = PropertyTypeSettingsCatalog::builtIns()->for($type, $typeVersion)?->setting($constraintKey)?->kind;
                if ($kind === PropertySettingKind::Options || $kind === PropertySettingKind::StringList) {
                    if (!($kind === PropertySettingKind::Options ? self::isScalarObjectList($constraintValue) : self::isStringList($constraintValue))) {
                        throw new StorageRejected('storage_schema_constraint_invalid');
                    }
                    continue;
                }
                // The columns of a rows field: a list of column objects, which Property checks below.
                if ($kind === PropertySettingKind::Columns) {
                    if (!is_array($constraintValue) || !array_is_list($constraintValue)) {
                        throw new StorageRejected('storage_schema_constraint_invalid');
                    }
                    continue;
                }
                if (!is_scalar($constraintValue)) {
                    throw new StorageRejected('storage_schema_constraint_invalid');
                }
            }
            if ($validateConstraints) {
                $this->assertConstraintsValid($type, $typeVersion, $constraints);
            }
            if ($type === 'datetime') {
                $constraints = self::canonicalDateTimeBounds($constraints);
            }
            $seen[$key] = true;
            $normalizedFields[] = [
                'key' => $key,
                'type' => $type,
                'type_version' => $typeVersion,
                'required' => $required,
                'visibility' => $visibility,
                'constraints' => $this->canonicalize($constraints),
            // A field is localized only when it says so; the key is kept only when
            // true, so a field that says nothing hashes as it always did.
            ] + (($field['localized'] ?? false) === true ? ['localized' => true] : [])
                // Encrypted («Шифровать»): kept only when true, like localized.
                + ($encrypted ? ['encrypted' => true] : [])
                // The field's write rules, each kept only when declared (RecordWriteRules).
                + (($field['create_only'] ?? false) === true ? ['create_only' => true] : [])
                + (($field[RecordWriteRules::REQUIRED_ON_CREATE] ?? false) === true ? [RecordWriteRules::REQUIRED_ON_CREATE => true] : [])
                + (($field['unique'] ?? false) === true ? ['unique' => true] : [])
                + (array_key_exists('target_same', $field) ? self::targetSame($field['target_same'], $type) : []);
        }
        [$uniques, $primary] = $this->normalizeWriteRules($normalizedFields, $definition['uniques'] ?? null, $definition['primary'] ?? null);

        return ['schema_id' => $schemaId, 'owner_package' => $ownerPackage, 'fields' => $normalizedFields]
            + ($partialLocales ? ['partial_locales' => true] : [])
            + ($reasonRequired ? ['reason_required' => true] : [])
            + ($relations !== [] ? ['relations' => $relations] : [])
            + ($uniques !== [] ? ['uniques' => $uniques] : [])
            + ($primary !== null ? ['primary' => $primary] : []);
    }

    /** @return array{target_same?: list<string>} */
    private static function targetSame(mixed $keys, string $type): array
    {
        if ($type !== 'record' || !self::isFieldKeyList($keys, 1)) {
            throw new StorageRejected(self::RULE_INVALID);
        }
        sort($keys, SORT_STRING);

        return ['target_same' => $keys];
    }

    /** A list of 1 (or $min) to 4 distinct field keys. */
    private static function isFieldKeyList(mixed $keys, int $min): bool
    {
        if (!is_array($keys) || !array_is_list($keys) || count($keys) < $min || count($keys) > 4
            || count(array_unique(array_map(static fn (mixed $key): string => is_string($key) ? $key : '', $keys))) !== count($keys)) {
            return false;
        }
        foreach ($keys as $key) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The write rules of a definition, checked against its fields (larena-specs
     * docs/architecture/storage-write-rules-in-schema-design-2026-12-08.md §2): a rule's field exists, is neither encrypted
     * nor localized and holds one value (a string, number, date, flag, choice or reference: not a list, rows or a
     * file); `primary.field` is a flag that is not `create_only`, its group one field or none; a field's `unique` and a `uniques` rule do not share a
     * name; `target_same` names other fields of the schema; `required_on_create` is not said of a `required` field, whose records all hold a
     * value already. Each refusal is storage_schema_rule_invalid.
     *
     * @param list<array<string, mixed>> $fields
     * @return array{0: list<array{key: string, fields: list<string>, archived?: string}>, 1: array{field: string, group?: list<string>}|null}
     */
    private function normalizeWriteRules(array $fields, mixed $uniques, mixed $primary): array
    {
        $byKey = [];
        foreach ($fields as $field) {
            $byKey[(string) $field['key']] = $field;
        }
        $keyable = function (string $key) use ($byKey): bool {
            $field = $byKey[$key] ?? null;
            if ($field === null || ($field['encrypted'] ?? false) === true || ($field['localized'] ?? false) === true) {
                return false;
            }
            $kind = $this->propertyTypes->resolve((string) $field['type'], (int) $field['type_version'])?->valueKind;

            return in_array($kind, self::KEYABLE_KINDS, true);
        };
        $names = [];
        foreach ($fields as $field) {
            $key = (string) $field['key'];
            if (($field['unique'] ?? false) === true) {
                if (!$keyable($key)) {
                    throw new StorageRejected(self::RULE_INVALID);
                }
                $names[$key] = true;
            }
            if (($field['create_only'] ?? false) === true && ($field['encrypted'] ?? false) === true) {
                throw new StorageRejected(self::RULE_INVALID);
            }
            if (($field[RecordWriteRules::REQUIRED_ON_CREATE] ?? false) === true && ($field['required'] ?? false) === true) {
                throw new StorageRejected(self::RULE_INVALID);
            }
            foreach ($field['target_same'] ?? [] as $same) {
                if ($same === $key || !$keyable((string) $same)) {
                    throw new StorageRejected(self::RULE_INVALID);
                }
            }
        }
        $normalizedUniques = [];
        if ($uniques !== null) {
            if (!is_array($uniques) || !array_is_list($uniques) || $uniques === []) {
                throw new StorageRejected(self::RULE_INVALID);
            }
            foreach ($uniques as $rule) {
                if (!is_array($rule) || array_diff(array_keys($rule), ['key', 'fields', 'archived']) !== []
                    || !is_string($rule['key'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $rule['key']) !== 1
                    || isset($names[$rule['key']])
                    || !self::isFieldKeyList($rule['fields'] ?? null, 1)
                    || !in_array($rule['archived'] ?? 'holds', ['holds', 'frees'], true)) {
                    throw new StorageRejected(self::RULE_INVALID);
                }
                foreach ($rule['fields'] as $key) {
                    if (!$keyable($key)) {
                        throw new StorageRejected(self::RULE_INVALID);
                    }
                }
                $names[$rule['key']] = true;
                // The fields in the order declared: the key is over them in this order.
                $normalizedUniques[] = ['key' => $rule['key'], 'fields' => $rule['fields']]
                    + (($rule['archived'] ?? 'holds') === 'frees' ? ['archived' => 'frees'] : []);
            }
            usort($normalizedUniques, static fn (array $left, array $right): int => $left['key'] <=> $right['key']);
        }
        $normalizedPrimary = null;
        if ($primary !== null) {
            // No group (one main record in the storage) is said by leaving `group` out; given, it names one field.
            $group = is_array($primary) && array_key_exists('group', $primary) ? $primary['group'] : [];
            $flag = is_array($primary) && is_string($primary['field'] ?? null) ? $primary['field'] : '';
            if (!is_array($primary) || array_diff(array_keys($primary), ['field', 'group']) !== []
                || !isset($byKey[$flag]) || ($byKey[$flag]['type'] ?? null) !== 'boolean'
                || ($byKey[$flag]['create_only'] ?? false) === true || ($byKey[$flag]['encrypted'] ?? false) === true
                || ($byKey[$flag]['localized'] ?? false) === true
                // One group field today: «Сделать основным» (VersionedStorage::switchPrimary()) groups by one.
                || (array_key_exists('group', $primary) && (!self::isFieldKeyList($group, 1) || count($group) !== 1))
                || in_array($flag, (array) $group, true)) {
                throw new StorageRejected(self::RULE_INVALID);
            }
            foreach ((array) $group as $key) {
                if (!$keyable((string) $key)) {
                    throw new StorageRejected(self::RULE_INVALID);
                }
            }
            $normalizedPrimary = ['field' => $flag] + ($group !== [] ? ['group' => array_values((array) $group)] : []);
        }

        return [$normalizedUniques, $normalizedPrimary];
    }

    /**
     * @return list<array{relation_key: string, kind: string, delete_policy: string, target_schema_id?: string, target_role_code?: string}>
     */
    private static function normalizeRelations(mixed $relations): array
    {
        if (!is_array($relations) || !array_is_list($relations)) {
            throw new StorageRejected('storage_schema_relation_invalid');
        }
        $normalized = [];
        $seen = [];
        foreach ($relations as $relation) {
            if (!is_array($relation)
                || array_diff(array_keys($relation), ['relation_key', 'kind', 'delete_policy', 'target_schema_id', 'target_role_code']) !== []
                || !is_string($relation['relation_key'] ?? null)
                || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $relation['relation_key']) !== 1
                || isset($seen[$relation['relation_key']])
                || !in_array($relation['kind'] ?? null, ['reference', 'tree_parent'], true)
                || !in_array($relation['delete_policy'] ?? null, ['restrict', 'cascade', 'detach'], true)) {
                throw new StorageRejected('storage_schema_relation_invalid');
            }
            $entry = ['relation_key' => $relation['relation_key'], 'kind' => $relation['kind'], 'delete_policy' => $relation['delete_policy']];
            foreach (['target_schema_id', 'target_role_code'] as $target) {
                if (array_key_exists($target, $relation)) {
                    if (!is_string($relation[$target]) || preg_match('/^[a-z][a-z0-9_.:-]{0,119}$/', $relation[$target]) !== 1) {
                        throw new StorageRejected('storage_schema_relation_invalid');
                    }
                    $entry[$target] = $relation[$target];
                }
            }
            $seen[$relation['relation_key']] = true;
            $normalized[] = $entry;
        }
        usort($normalized, static fn (array $left, array $right): int => $left['relation_key'] <=> $right['relation_key']);

        return $normalized;
    }

    /**
     * The values of a record normalized and validated by the fields' Property types.
     *
     * $sealedAsStored is for checks of stored versions (a field change, a planned migration): the envelope of an
     * encrypted field is kept as it is stored (its shape checked) instead of being validated as a value, and an empty
     * value a version written before «empty is no value» holds is carried as it is. A write always passes plaintext
     * (StorageFieldSealer opens the envelopes first), so its values are validated before they are encrypted, and an
     * empty value of a write is no value (isEmptyValue()): it is not kept, and a required field holding one is missing.
     *
     * Values the schema refuses are StorageValuesRejected: the reason code is the first refused field's
     * (storage_record_unknown_field, storage_record_required_field_missing, storage_record_field_invalid), and every
     * refused field is named with its rule.
     *
     * @param array<array-key, mixed> $values
     * @param list<string> $mustHold the fields this write must leave with a value (RecordWriteRules::mustHold()); one
     *        without is refused as storage_record_required_on_create
     * @return array<string, mixed>
     */
    public function normalizeValues(StorageSchemaVersion $schema, #[\SensitiveParameter] array $values, bool $sealedAsStored = false, array $mustHold = []): array
    {
        if ($values !== [] && array_is_list($values)) {
            throw new StorageRejected('storage_record_values_invalid');
        }
        $fields = [];
        foreach ($schema->fields as $field) {
            $constraints = is_array($field['constraints'] ?? null) ? $field['constraints'] : [];
            $this->assertConstraintsValid(
                (string) ($field['type'] ?? ''),
                (int) ($field['type_version'] ?? 0),
                $constraints,
            );
            $fields[(string) $field['key']] = $field;
        }
        // Every refused field is named (StorageValuesRejected), in the order the check always had: the fields the
        // schema has not, then the schema's fields in their order. The reason code is the first one's.
        $violations = [];
        foreach ($values as $key => $_value) {
            if (!is_string($key) || !isset($fields[$key])) {
                $violations[] = ['field' => (string) $key, 'rule' => StorageValuesRejected::UNKNOWN_FIELD, 'detail' => null];
            }
        }

        // An empty value is no value (self::isEmptyValue()), whoever writes: a field of the schema sent empty is a field
        // not sent, so the version keeps none and a required one is missing. A key the schema has not is refused above
        // whatever it holds. Values as stored (a schema migration, a field change) are carried as they are: a version
        // written before this rule keeps its `""`, and is no other record for it.
        if (!$sealedAsStored) {
            foreach ($values as $key => $value) {
                if (is_string($key) && isset($fields[$key]) && self::isEmptyValue($value)) {
                    unset($values[$key]);
                }
            }
        }

        $normalized = [];
        foreach ($fields as $key => $field) {
            if (!array_key_exists($key, $values)) {
                if (($field['required'] ?? false) === true) {
                    $violations[] = ['field' => $key, 'rule' => StorageValuesRejected::REQUIRED_FIELD_MISSING, 'detail' => null];
                } elseif (in_array($key, $mustHold, true)) {
                    $violations[] = ['field' => $key, 'rule' => RecordWriteRules::REQUIRED_ON_CREATE, 'detail' => null];
                }
                continue;
            }
            if ($sealedAsStored && ($field['encrypted'] ?? false) === true && StorageFieldEnvelope::isEnvelope($values[$key])) {
                // A bad envelope has its own refusal; a field refused before it still comes first, as it always did.
                if ($violations !== []) {
                    throw new StorageValuesRejected($violations);
                }
                StorageFieldEnvelope::fromValue($values[$key]);
                $normalized[$key] = $values[$key];
                continue;
            }
            $result = $this->propertyTypes->normalizeAndValidate(
                (string) $field['type'],
                (int) $field['type_version'],
                $values[$key],
                is_array($field['constraints'] ?? null) ? $field['constraints'] : [],
            );
            if (!$result->canBePersistedByOwner()) {
                $violations[] = ['field' => $key, 'rule' => StorageValuesRejected::FIELD_INVALID, 'detail' => $result->errors[0] ?? null];
                continue;
            }
            // What the type makes empty is no value either (Property turns a value of spaces alone into one,
            // larena-property#4).
            // (A stored version is read as it always was: only `""` and `[]` were empty to a required field.)
            $empty = $sealedAsStored
                ? $result->normalizedValue === [] || $result->normalizedValue === ''
                : self::isEmptyValue($result->normalizedValue);
            if ($empty && ($field['required'] ?? false) === true) {
                $violations[] = ['field' => $key, 'rule' => StorageValuesRejected::REQUIRED_FIELD_MISSING, 'detail' => null];
                continue;
            }
            if ($empty && in_array($key, $mustHold, true)) {
                $violations[] = ['field' => $key, 'rule' => RecordWriteRules::REQUIRED_ON_CREATE, 'detail' => null];
                continue;
            }
            if ($empty && !$sealedAsStored) {
                continue;
            }
            $normalized[$key] = $result->normalizedValue;
        }
        if ($violations !== []) {
            throw new StorageValuesRejected($violations);
        }

        return $normalized;
    }

    /**
     * Whether a value is no value: `null`, an empty list, or a string of nothing but spaces (what a string type itself
     * reads as none). `false`, `0` and `"0"` are values. The one definition of «empty» of a record's values: the write
     * keeps no such value (normalizeValues()), a required field holding one is missing, and a screen may read one as
     * none.
     */
    public static function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === []
            || (is_string($value) && preg_match('/\A[\s\p{Z}\x{FEFF}]*\z/u', $value) === 1);
    }

    /**
     * The values without the ones that are no value (isEmptyValue()): what a version written today keeps of values
     * an older version may still hold, `""` or `null` among them.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function withoutEmptyValues(#[\SensitiveParameter] array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => !self::isEmptyValue($value));
    }

    /** @param array<string, mixed> $constraints */
    private function assertConstraintsValid(string $type, int $version, array $constraints): void
    {
        if (!$this->propertyTypes instanceof PropertyConstraintValidator
            || !$this->propertyTypes->validateConstraints($type, $version, $constraints)->canBePersistedByOwner()) {
            throw new StorageRejected('storage_schema_constraint_invalid');
        }
    }

    /**
     * Stores datetime `min`/`max` bounds in the canonical `YYYY-MM-DDTHH:MM:SS` form so the
     * schema definition and its digest do not depend on the accepted input format.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private static function canonicalDateTimeBounds(array $constraints): array
    {
        foreach (['min', 'max'] as $bound) {
            $value = $constraints[$bound] ?? null;
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value) === 1) {
                $constraints[$bound] = $value . ':00';
            }
        }

        return $constraints;
    }

    private static function isStringList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }

    private static function isScalarObjectList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_array($item) || $item === [] || array_is_list($item)) {
                return false;
            }
            foreach ($item as $itemKey => $itemValue) {
                if (!is_string($itemKey) || !is_scalar($itemValue)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function canonicalJson(mixed $value): string
    {
        return json_encode(
            $this->canonicalize($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /** @return array<string, mixed> */
    public function decodeObject(string $json, string $reason): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new StorageRejected($reason);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new StorageRejected($reason);
        }

        return $decoded;
    }

    /**
     * The stored values of a record version (`values_json`): an object of field values. A version without a single
     * value is a legal one — a record none of whose fields is filled — and it is stored as canonicalJson() writes an
     * empty array, `[]`; it is read as no values, and so is `{}`. A list that is not empty is no set of values.
     *
     * @return array<string, mixed>
     */
    public function decodeValues(string $json, string $reason = 'storage_record_values_corrupt'): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new StorageRejected($reason);
        }
        if ($decoded === []) {
            return [];
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new StorageRejected($reason);
        }

        return $decoded;
    }

    public function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }
}
