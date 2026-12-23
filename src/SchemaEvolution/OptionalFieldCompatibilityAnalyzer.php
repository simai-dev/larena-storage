<?php

declare(strict_types=1);

namespace Larena\Storage\SchemaEvolution;

final readonly class OptionalFieldCompatibilityAnalyzer
{
    /**
     * The class of a change of the write rules alone (a field's create_only, required_on_create, unique, target_same;
     * the schema's uniques, primary): no record value changes and no version is rewritten; the keys are built over the records as they are,
     * and records that break a rule refuse it (DatabaseStorageSchemaEvolution, RecordWriteRules).
     */
    public const WRITE_RULES = 'write_rules';

    /** The write rule keys of a field. */
    public const FIELD_RULE_KEYS = ['create_only', 'required_on_create', 'unique', 'target_same'];

    public function __construct(private SchemaDefinitionNormalizer $normalizer)
    {
    }

    /**
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>} $source
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>} $target
     * @return array{compatible: bool, compatibility_class: string, added_optional_count: int, reason_codes: list<string>}
     */
    public function analyze(array $source, array $target): array
    {
        $reasons = [];
        if ($source['schema_id'] !== $target['schema_id'] || $source['owner_package'] !== $target['owner_package']) {
            $reasons[] = 'storage_schema_migration_identity_changed';
        }
        // A change of the write rules is a change of its own: nothing else changes with it.
        if ($this->normalizer->canonicalJson(self::rulesOf($source)) !== $this->normalizer->canonicalJson(self::rulesOf($target))) {
            if ($this->normalizer->canonicalJson(self::withoutRules($source)['fields']) !== $this->normalizer->canonicalJson(self::withoutRules($target)['fields'])) {
                $reasons[] = 'storage_schema_migration_rules_combined';
            }

            return [
                'compatible' => $reasons === [],
                'compatibility_class' => $reasons === [] ? self::WRITE_RULES : 'incompatible',
                'added_optional_count' => 0,
                'reason_codes' => $reasons,
            ];
        }

        $sourceByKey = [];
        $sourceOrder = [];
        foreach ($source['fields'] as $field) {
            $key = (string) $field['key'];
            $sourceByKey[$key] = $field;
            $sourceOrder[] = $key;
        }
        $targetByKey = [];
        $targetOldOrder = [];
        $added = [];
        foreach ($target['fields'] as $field) {
            $key = (string) $field['key'];
            $targetByKey[$key] = $field;
            if (isset($sourceByKey[$key])) {
                $targetOldOrder[] = $key;
            } else {
                $added[] = $field;
            }
        }

        foreach ($sourceByKey as $key => $field) {
            if (!isset($targetByKey[$key])) {
                $reasons[] = 'storage_schema_migration_field_removed';
                continue;
            }
            if ($this->normalizer->canonicalJson($field) !== $this->normalizer->canonicalJson($targetByKey[$key])) {
                $reasons[] = 'storage_schema_migration_existing_field_changed';
            }
        }
        if ($targetOldOrder !== $sourceOrder) {
            $reasons[] = 'storage_schema_migration_field_order_changed';
        }
        foreach ($added as $field) {
            if (($field['required'] ?? false) !== false) {
                $reasons[] = 'storage_schema_migration_required_field_added';
            }
            // Records written before the field have no value for it, so only a constraint that
            // never applies to an absent value is accepted: the target of a record@1 reference, the
            // options of a choice field and how many of them several choices may hold, the source of a lookup.
            $constraints = $field['constraints'] ?? [];
            $constraintKeys = is_array($constraints) ? array_keys($constraints) : null;
            if ($constraintKeys !== null) {
                sort($constraintKeys);
            }
            $allowedKeys = match ($field['type'] ?? null) {
                'record' => [['target_structure_id']],
                'choice' => [['options']],
                'choices' => [['options'], ['max_items', 'options']],
                // The source of a lookup field names where its values come from.
                'lookup' => [['source']],
                // How a phone typed without «+» is read; it never applies to an absent value.
                'phone' => [['default_country']],
                // How long formatted text may be; an absent value has no length. A content field (its blocks) has no
                // settings, so it is added with none, like any other optional field.
                'html' => [['max_length']],
                default => [],
            };
            if ($constraints !== [] && !in_array($constraintKeys, $allowedKeys, true)) {
                $reasons[] = 'storage_schema_migration_added_field_constraints_unsupported';
            }
        }
        if ($added === [] && $reasons === []) {
            $reasons[] = 'storage_schema_migration_no_changes';
        }

        $reasons = array_values(array_unique($reasons));

        return [
            'compatible' => $reasons === [],
            'compatibility_class' => $reasons === [] ? 'optional_additions' : 'incompatible',
            'added_optional_count' => count(array_filter($added, static fn (array $field): bool => ($field['required'] ?? false) === false)),
            'reason_codes' => $reasons,
        ];
    }

    /**
     * An owner-declared transform: fields may be removed, retyped, made
     * required or optional, reordered and added. Only the schema identity is
     * fixed; whether every existing record survives the rewrite is decided per
     * record by DeclaredFieldValueTransform and the target types.
     *
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>} $source
     * @param array{schema_id: string, owner_package: string, fields: list<array<string, mixed>>} $target
     * @return array{compatible: bool, compatibility_class: string, added_optional_count: int, reason_codes: list<string>}
     */
    public function analyzeDeclared(array $source, array $target): array
    {
        $reasons = [];
        if ($source['schema_id'] !== $target['schema_id'] || $source['owner_package'] !== $target['owner_package']) {
            $reasons[] = 'storage_schema_migration_identity_changed';
        }
        if ($this->normalizer->canonicalJson(self::rulesOf($source)) !== $this->normalizer->canonicalJson(self::rulesOf($target))) {
            $reasons[] = 'storage_schema_migration_rules_combined';
        }
        $sourceKeys = array_map(static fn (array $field): string => (string) $field['key'], $source['fields']);
        $added = array_filter($target['fields'], static fn (array $field): bool => !in_array((string) $field['key'], $sourceKeys, true));
        if ($this->normalizer->canonicalJson($source['fields']) === $this->normalizer->canonicalJson($target['fields'])) {
            $reasons[] = 'storage_schema_migration_no_changes';
        }

        return [
            'compatible' => $reasons === [],
            'compatibility_class' => $reasons === [] ? 'declared_transform' : 'incompatible',
            'added_optional_count' => count(array_filter($added, static fn (array $field): bool => ($field['required'] ?? false) === false)),
            'reason_codes' => $reasons,
        ];
    }

    /**
     * The write rules of a definition: each field's rule keys and the schema's uniques and primary.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public static function rulesOf(array $definition): array
    {
        $fields = [];
        foreach (is_array($definition['fields'] ?? null) ? $definition['fields'] : [] as $field) {
            $rules = array_intersect_key($field, array_flip(self::FIELD_RULE_KEYS));
            if ($rules !== []) {
                $fields[(string) $field['key']] = $rules;
            }
        }
        ksort($fields);

        return ['fields' => $fields] + array_intersect_key($definition, ['uniques' => true, 'primary' => true]);
    }

    /**
     * The definition without its write rules.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public static function withoutRules(array $definition): array
    {
        unset($definition['uniques'], $definition['primary']);
        $definition['fields'] = array_map(
            static fn (array $field): array => array_diff_key($field, array_flip(self::FIELD_RULE_KEYS)),
            is_array($definition['fields'] ?? null) ? $definition['fields'] : [],
        );

        return $definition;
    }
}
