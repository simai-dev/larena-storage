<?php

declare(strict_types=1);

namespace Larena\Storage\Exceptions;

/**
 * A package moves its schema to a new definition (StoragePackageSchemas::register()), and the values of its records
 * would not carry over: nothing is changed, and the refusal names every record and field that stops it (up to
 * REPORT_LIMIT of them, with how many there are in all), never a value — a value may be a secret.
 *
 * `rule` is the rule of the record's write the value breaks (StorageValuesRejected's own, RecordWriteRules'
 * reference_target_unavailable / reference_target_foreign) or `value_unconvertible`: a value of a field whose type
 * changed that no fixed rule converts (DeclaredFieldValueTransform).
 *
 * A definition that leaves out a field some record holds a value in is refused the same way under its own reason
 * (FIELD_REMOVAL, rule `field_removed`): a package with no person never erases values; a field no record fills, or a
 * schema of no records, loses it freely.
 */
final class StoragePackageSchemaValuesRejected extends StorageRejected
{
    public const REASON = 'storage_package_schema_values_rejected';

    /** The reason of a definition that removes a field some record holds a value in. */
    public const FIELD_REMOVAL = 'storage_package_schema_field_removal_rejected';

    /** The rule of a record whose value the removed field holds. */
    public const FIELD_REMOVED = 'field_removed';

    /** A value of a retyped field that no fixed rule converts. */
    public const VALUE_UNCONVERTIBLE = 'value_unconvertible';

    /** How many records and fields a refusal names; $total says how many there are. */
    public const REPORT_LIMIT = 100;

    /**
     * @param non-empty-list<array{record_id: string, field: string, rule: string}> $violations the first ones, by record id
     * @param int $total how many record-field violations there are in all
     * @param self::REASON|self::FIELD_REMOVAL $reason
     */
    public function __construct(public readonly array $violations, public readonly int $total, string $reason = self::REASON)
    {
        parent::__construct($reason);
    }
}
