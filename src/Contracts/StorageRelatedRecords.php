<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * «Has a record of $schemaId that names it»: a condition of StorageRecordSearchQuery ($alsoRelated, $related) on the
 * records of another schema of the package, whose record@1 field $field names the searched record. For the code of
 * packages: REST and the operations take no such condition.
 *
 * Only current, not archived records of $schemaId count, whatever the search says of its own archive. The database
 * matches them, so any number of them may; one record is found once, however many of them name it.
 *
 * The right to read $schemaId is asked of the whole schema. A person limited to spaces reads a schema of spaces in part,
 * so such a schema is closed to them here, as one they have no right to; the searched records the caller narrows ($recordIds).
 */
final readonly class StorageRelatedRecords
{
    /**
     * Checked by the search. Without $text and $filters any record naming the searched one is enough.
     *
     * @param string $field the field of $schemaId that names the searched record; not encrypted, its target the searched
     *        schema
     * @param array<array-key, mixed> $textFields the fields of $schemaId $text is looked for in
     * @param array<array-key, mixed> $filters by field of $schemaId: {operator, value} or {operator, values}
     */
    public function __construct(
        public string $schemaId,
        public string $field,
        public ?string $text = null,
        public array $textFields = [],
        public array $filters = [],
    ) {
    }
}
