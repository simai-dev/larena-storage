<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageSchemaEvolution;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StoragePackageSchemaValuesRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Exceptions\StorageRuleViolations;
use Larena\Storage\Exceptions\StorageValuesRejected;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\SchemaEvolution\DeclaredFieldValueTransform;
use Larena\Storage\SchemaEvolution\OptionalFieldCompatibilityAnalyzer;
use Larena\Storage\SchemaEvolution\SchemaDefinitionNormalizer;
use Larena\Storage\View\StorageViewSync;
use stdClass;

/**
 * StoragePackageSchemas over a versioned storage and a schema evolution of its own, both built with
 * PackageSchemaAuthorizer (the provider does that; neither is the application's). Not bound to any route, operation
 * or command.
 *
 * A package that changed its definition moves its schema through the schema evolution (plan, then apply, as its
 * package actor, with the evolution's Audit events): its records' values are rewritten by the evolution's declared
 * transform, after this class has checked every one of them carries over (see register()). A change of the fields and
 * of the write rules at once (a field retyped to a reference with `target_same`) is two versions, as the evolution
 * takes them: the fields first, under the old rules, then the rules. A field that becomes `required` gives up its
 * `required_on_create`, and a field the definition leaves out its rules, in a version of their own before them.
 */
final readonly class PackageSchemaRegistration implements StoragePackageSchemas
{
    private SchemaDefinitionNormalizer $normalizer;
    private DeclaredFieldValueTransform $transform;

    public function __construct(
        private VersionedStorage $storage,
        PropertyTypeRegistry $propertyTypes,
        // Without it a changed definition is refused (storage_package_schema_changed), as before the evolution path.
        private ?StorageSchemaEvolution $evolution = null,
        // The витрина of a schema gets the columns of the next version before its move, outside the apply transaction,
        // as the workbench prepares a structure change (StorageViewSync::prepareChange()).
        private ?StorageViewSync $views = null,
    ) {
        $this->normalizer = new SchemaDefinitionNormalizer($propertyTypes);
        $this->transform = new DeclaredFieldValueTransform();
    }

    public function register(string $package, array $definition): StorageSchemaVersion
    {
        PackageSchemaOwnership::assertPackage($package);
        PackageSchemaOwnership::assertOwner($package, $definition['owner_package'] ?? null);
        $normalized = $this->normalizer->normalize($definition);
        $schemaId = $normalized['schema_id'];
        $hash = hash('sha256', $this->normalizer->canonicalJson($normalized));
        if ($this->head($schemaId) === null) {
            try {
                return $this->storage->registerSchemaVersion($definition, null, self::ACTOR_PREFIX . $package);
            } catch (StorageConflict $conflict) {
                // Another run registered it meanwhile: the same definition is that run's version.
                return $this->inForce($schemaId, $hash) ?? throw $conflict;
            }
        }
        $inForce = $this->inForce($schemaId, $hash);
        if ($inForce !== null) {
            return $inForce;
        }
        if ($this->evolution === null) {
            throw new StorageConflict('storage_package_schema_changed');
        }
        try {
            return $this->evolve($package, $normalized, $hash);
        } catch (StoragePackageSchemaValuesRejected|StorageRuleViolations $refused) {
            throw $refused;
        } catch (StorageRejected $rejected) {
            // Another run moved it to this definition meanwhile (its head is no longer the one planned from).
            return $this->inForce($schemaId, $hash) ?? throw $rejected;
        }
    }

    /**
     * The version in force for this definition, null when the schema has none for it: the head when the definition is
     * the head's, and the head too when it is an earlier version's — a package's older code (a rollback, a migration of
     * an earlier release) never moves the schema back, which would rewrite the records' values again, and is not
     * refused either, so the site still boots; the version returned says which definition is in force.
     */
    private function inForce(string $schemaId, string $hash): ?StorageSchemaVersion
    {
        $head = $this->head($schemaId);
        if ($head === null) {
            return null;
        }
        $current = new StorageSchemaVersionRef($schemaId, (int) $head->current_version);
        if (hash_equals((string) $head->current_hash, $hash)) {
            return $this->storage->schemaVersion($current);
        }
        $earlier = $this->storage->connection()->table('larena_storage_schema_versions')
            ->where('schema_id', $schemaId)
            ->where('version', '<', $current->version)
            ->where('definition_hash', $hash)
            ->exists();

        return $earlier ? $this->storage->schemaVersion($current) : null;
    }

    private function head(string $schemaId): ?stdClass
    {
        $head = $this->storage->connection()->table('larena_storage_schemas')->where('schema_id', $schemaId)->first();

        return $head instanceof stdClass ? $head : null;
    }

    /**
     * Moves the package's schema from its head to the definition: every record's values are checked first, then the
     * evolution plans and applies, as the package's actor. The records the first plan names must be the ones checked,
     * else the move is refused (storage_schema_migration_record_heads_stale) and may run again.
     *
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>, reason_required?: true} $target
     */
    private function evolve(string $package, array $target, string $hash): StorageSchemaVersion
    {
        $evolution = $this->evolution ?? throw new StorageConflict('storage_package_schema_changed');
        $schemaId = $target['schema_id'];
        $head = $this->head($schemaId) ?? throw new StorageConflict('storage_package_schema_changed');
        $source = new StorageSchemaVersionRef($schemaId, (int) $head->current_version);
        $sourceDefinition = $this->definition($source);
        // A package moves only its own schema; the evolution keeps the owner of a schema as it is besides.
        PackageSchemaOwnership::assertOwner($package, $sourceDefinition['owner_package']);
        $fieldsChange = $this->normalizer->canonicalJson(OptionalFieldCompatibilityAnalyzer::withoutRules($sourceDefinition))
            !== $this->normalizer->canonicalJson(OptionalFieldCompatibilityAnalyzer::withoutRules($target));
        $rulesChange = $this->normalizer->canonicalJson(OptionalFieldCompatibilityAnalyzer::rulesOf($sourceDefinition))
            !== $this->normalizer->canonicalJson(OptionalFieldCompatibilityAnalyzer::rulesOf($target));
        $checked = $this->assertValuesCarryOver($source, $sourceDefinition, $target, $hash);
        $actor = self::ACTOR_PREFIX . $package;

        $freed = $fieldsChange ? $this->withRulesGivenUp($sourceDefinition, $target) : $sourceDefinition;
        if ($freed !== $sourceDefinition) {
            $plan = $evolution->plan($source, $freed, $actor);
            $this->assertPlannedChecked($plan->records, $checked);
            $source = $evolution->apply($plan->planRef, $plan->planHash, $actor)->target;
            $sourceDefinition = $freed;
            $rulesChange = $this->normalizer->canonicalJson(OptionalFieldCompatibilityAnalyzer::rulesOf($sourceDefinition))
                !== $this->normalizer->canonicalJson(OptionalFieldCompatibilityAnalyzer::rulesOf($target));
        }
        if ($fieldsChange) {
            $step = $rulesChange ? $this->withRulesOf($target, $sourceDefinition) : $target;
            $plan = $evolution->plan($source, $step, $actor, null, null, null, true);
            $this->assertPlannedChecked($plan->records, $checked);
            $checked = null;
            $this->views?->prepareChange($schemaId, $step['fields']);
            $source = $evolution->apply($plan->planRef, $plan->planHash, $actor)->target;
        }
        if ($rulesChange) {
            $plan = $evolution->plan($source, $target, $actor);
            if ($checked !== null) {
                $this->assertPlannedChecked($plan->records, $checked);
            }
            $this->views?->prepareChange($schemaId, $target['fields']);
            $source = $evolution->apply($plan->planRef, $plan->planHash, $actor)->target;
        }

        return $this->storage->schemaVersion($source);
    }

    /**
     * Whether every current record's values carry over to the definition, as the evolution's declared transform would
     * write them: no field the definition leaves out holds a value (else StoragePackageSchemaValuesRejected
     * storage_package_schema_field_removal_rejected, before any other refusal); a retyped value converts by its fixed rules, the values are valid under the target's fields, a value
     * that becomes a reference to a package's schema (`target_schema_id`) is the id of a record of that schema (archived
     * or not: the reference was there before) and, with `target_same`, that record holds the same values in those
     * fields; and the target's unique and «one main» rules hold. Refused with every record and field that stops it
     * (StoragePackageSchemaValuesRejected), or with the broken rules (StorageRuleViolations); nothing is written.
     *
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>} $sourceDefinition
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>, reason_required?: true} $target
     * @return array<string, string> the content hash of each record's current version, by record id
     */
    private function assertValuesCarryOver(StorageSchemaVersionRef $source, array $sourceDefinition, array $target, string $hash): array
    {
        $targetSchema = new StorageSchemaVersion(
            new StorageSchemaVersionRef($source->schemaId, $source->version + 1),
            $target['owner_package'],
            $target['fields'],
            $hash,
            'system:analysis',
            null,
            gmdate('Y-m-d H:i:s'),
            ($target['reason_required'] ?? false) === true,
            StorageSchemaVersion::rulesOf($target),
        );
        $sourceFields = [];
        foreach ($sourceDefinition['fields'] as $field) {
            $sourceFields[(string) $field['key']] = $field;
        }
        $reference = static fn (array $field): array => [$field['type'] ?? null, $field['type_version'] ?? null, $field['constraints'] ?? null, $field['target_same'] ?? []];
        // The references the move sets: a field that becomes one, or whose target or target_same changes.
        $references = [];
        foreach ($target['fields'] as $field) {
            $targetSchemaId = ($field['type'] ?? null) === 'record' ? ($field['constraints']['target_schema_id'] ?? null) : null;
            $key = (string) $field['key'];
            if (is_string($targetSchemaId) && ($field['encrypted'] ?? false) !== true
                && (!isset($sourceFields[$key]) || $reference($sourceFields[$key]) !== $reference($field))) {
                $references[$key] = ['schema_id' => $targetSchemaId, 'same' => array_map('strval', $field['target_same'] ?? [])];
            }
        }

        // The fields the definition leaves out: a value one of them holds would be erased (DeclaredFieldValueTransform
        // drops it), which a package with no person never does.
        $targetKeys = array_map(static fn (array $field): string => (string) $field['key'], $target['fields']);
        $removed = array_values(array_diff(array_keys($sourceFields), $targetKeys));
        $removals = [];
        $removalTotal = 0;
        $violations = [];
        $total = 0;
        $heads = [];
        $keyed = [];
        $after = '';
        do {
            $rows = $this->storage->connection()->table('larena_storage_records as heads')
                ->join('larena_storage_record_versions as versions', static function ($join): void {
                    $join->on('versions.schema_id', '=', 'heads.schema_id')
                        ->on('versions.record_id', '=', 'heads.record_id')
                        ->on('versions.revision', '=', 'heads.current_revision');
                })
                ->where('heads.schema_id', $source->schemaId)
                ->where('heads.record_id', '>', $after)
                ->orderBy('heads.record_id')
                ->limit(500)
                ->get(['heads.record_id', 'heads.current_hash', 'versions.values_json', 'versions.operation'])
                ->all();
            foreach ($rows as $row) {
                $recordId = (string) $row->record_id;
                $after = $recordId;
                $heads[$recordId] = (string) $row->current_hash;
                $values = $this->normalizer->decodeValues((string) $row->values_json);
                foreach ($removed as $key) {
                    if (array_key_exists($key, $values) && self::holdsValue($values[$key])) {
                        $removalTotal++;
                        if (count($removals) < StoragePackageSchemaValuesRejected::REPORT_LIMIT) {
                            $removals[] = ['record_id' => $recordId, 'field' => $key, 'rule' => StoragePackageSchemaValuesRejected::FIELD_REMOVED];
                        }
                    }
                }
                $broken = $this->brokenFields($sourceFields, $targetSchema, $references, $values, $normalized);
                foreach ($broken as $field => $rule) {
                    $total++;
                    if (count($violations) < StoragePackageSchemaValuesRejected::REPORT_LIMIT) {
                        $violations[] = ['record_id' => $recordId, 'field' => $field, 'rule' => $rule];
                    }
                }
                if ($broken === []) {
                    $keyed[] = ['record_id' => $recordId, 'values' => $normalized, 'archived' => (string) $row->operation === RecordWriteRules::ARCHIVING_OPERATION];
                }
            }
        } while (count($rows) === 500);
        if ($removals !== []) {
            throw new StoragePackageSchemaValuesRejected($removals, $removalTotal, StoragePackageSchemaValuesRejected::FIELD_REMOVAL);
        }
        if ($violations !== []) {
            throw new StoragePackageSchemaValuesRejected($violations, $total);
        }
        $ruleViolations = RecordWriteRules::violations($targetSchema, $keyed);
        if ($ruleViolations !== []) {
            throw new StorageRuleViolations($ruleViolations);
        }

        return $heads;
    }

    /**
     * The fields of one record whose values do not carry over, with the rule each breaks; $normalized is set to the
     * record's values under the target when none is broken.
     *
     * @param array<string, array<string, mixed>> $sourceFields
     * @param array<string, array{schema_id: string, same: list<string>}> $references
     * @param array<string, mixed> $values
     * @param-out array<string, mixed> $normalized
     * @return array<string, string>
     */
    private function brokenFields(array $sourceFields, StorageSchemaVersion $target, array $references, #[\SensitiveParameter] array $values, ?array &$normalized): array
    {
        $normalized = [];
        $broken = [];
        $converted = [];
        // As DeclaredFieldValueTransform::apply(), field by field, so the field a value fails in is named.
        foreach ($target->fields as $field) {
            $key = (string) $field['key'];
            if (!array_key_exists($key, $values) || $values[$key] === null) {
                continue;
            }
            $from = isset($sourceFields[$key]) ? (string) ($sourceFields[$key]['type'] ?? '') : null;
            $to = (string) ($field['type'] ?? '');
            try {
                $converted[$key] = $from === null || $from === $to ? $values[$key] : $this->transform->convertValue($values[$key], $to);
            } catch (StorageRejected) {
                $broken[$key] = StoragePackageSchemaValuesRejected::VALUE_UNCONVERTIBLE;
            }
        }
        if ($broken !== []) {
            return $broken;
        }
        try {
            $normalized = $this->normalizer->normalizeValues($target, $converted, true);
        } catch (StorageValuesRejected $rejected) {
            foreach ($rejected->violations as $violation) {
                $broken[$violation['field']] ??= $violation['rule'];
            }

            return $broken;
        }
        foreach ($references as $key => $reference) {
            $value = $normalized[$key] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $named = $this->recordValues($reference['schema_id'], $value);
            if ($named === null) {
                $broken[$key] = RecordWriteRules::REFERENCE_UNAVAILABLE;
                continue;
            }
            foreach ($reference['same'] as $other) {
                if (($named[$other] ?? null) !== ($normalized[$other] ?? null)) {
                    $broken[$key] = RecordWriteRules::REFERENCE_FOREIGN;
                    break;
                }
            }
        }

        return $broken;
    }

    /**
     * Whether a stored value of a field the definition leaves out is one a package may not erase: anything but no value
     * at all (`null`, `""`, `[]`). A string of spaces alone — kept by a version written before «an empty value is no
     * value» — and a composite value (a list, a value per locale) holding one are values: what they hold is not judged.
     */
    private static function holdsValue(mixed $value): bool
    {
        return $value !== null && $value !== '' && $value !== [];
    }

    /**
     * The values of the current version of a record of the schema, null when it has none by that id.
     *
     * @return array<string, mixed>|null
     */
    private function recordValues(string $schemaId, string $recordId): ?array
    {
        if (preg_match('/\Arecord-[0-9a-f]{32}\z/D', $recordId) !== 1) {
            return null;
        }
        $json = $this->storage->connection()->table('larena_storage_records as heads')
            ->join('larena_storage_record_versions as versions', static function ($join): void {
                $join->on('versions.schema_id', '=', 'heads.schema_id')
                    ->on('versions.record_id', '=', 'heads.record_id')
                    ->on('versions.revision', '=', 'heads.current_revision');
            })
            ->where('heads.schema_id', $schemaId)
            ->where('heads.record_id', $recordId)
            ->value('versions.values_json');

        return is_string($json) ? $this->normalizer->decodeValues($json) : null;
    }

    /**
     * The records a plan names are the ones whose values were checked, at the same content.
     *
     * @param list<\Larena\Storage\Contracts\StorageSchemaMigrationRecordHead> $planned
     * @param array<string, string> $checked
     */
    private function assertPlannedChecked(array $planned, array $checked): void
    {
        $heads = [];
        foreach ($planned as $record) {
            $heads[$record->before->recordId] = $record->contentHash;
        }
        ksort($heads);
        ksort($checked);
        if ($heads !== $checked) {
            throw new StorageConflict('storage_schema_migration_record_heads_stale');
        }
    }

    /**
     * The target's fields under the source's write rules: the first of the two versions of a move that changes both
     * (the evolution takes a change of the rules alone). A field keeps the rules it had; a field it did not have, none.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function withRulesOf(array $target, array $source): array
    {
        $rules = OptionalFieldCompatibilityAnalyzer::rulesOf($source);
        $definition = OptionalFieldCompatibilityAnalyzer::withoutRules($target);
        foreach ($definition['fields'] as $index => $field) {
            $definition['fields'][$index] = $field + ($rules['fields'][(string) $field['key']] ?? []);
        }

        return $definition + array_intersect_key($source, ['uniques' => true, 'primary' => true]);
    }

    /**
     * The source without the rules its fields cannot keep on the way to the target: `required_on_create` on a field the
     * target makes `required` (the two are not said together), every rule of a field the target leaves out.
     *
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>} $source
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>, reason_required?: true} $target
     * @return array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>}
     */
    private function withRulesGivenUp(array $source, array $target): array
    {
        $kept = array_column($target['fields'], null, 'key');
        foreach ($source['fields'] as $index => $field) {
            $next = $kept[(string) $field['key']] ?? null;
            $given = $next === null
                ? OptionalFieldCompatibilityAnalyzer::FIELD_RULE_KEYS
                : (($next['required'] ?? false) === true ? [RecordWriteRules::REQUIRED_ON_CREATE] : []);
            $source['fields'][$index] = array_diff_key($field, array_flip($given));
        }

        return $source;
    }

    /**
     * The normalized definition of a version of the schema, as stored.
     *
     * @return array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>}
     */
    private function definition(StorageSchemaVersionRef $ref): array
    {
        $json = $this->storage->connection()->table('larena_storage_schema_versions')
            ->where('schema_id', $ref->schemaId)
            ->where('version', $ref->version)
            ->value('definition');
        if (!is_string($json)) {
            throw new StorageRejected('storage_schema_version_unknown');
        }

        return $this->normalizer->normalize($this->normalizer->decodeObject($json, 'storage_schema_definition_corrupt'));
    }
}
