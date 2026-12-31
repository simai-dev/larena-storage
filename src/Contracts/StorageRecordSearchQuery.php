<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use DateTimeInterface;

/** A search of a package schema's current records (StorageRecordSearch). */
final readonly class StorageRecordSearchQuery
{
    /**
     * The lists are checked by the search (they may come from a request as they are).
     *
     * @param array<array-key, mixed> $textFields the fields $text is looked for in
     * @param array<array-key, mixed> $filters by field: {operator, value} or {operator, values}
     * @param array<array-key, mixed> $sort list of {field, direction}
     * @param array<array-key, mixed> $sortable the fields (and `_created_at`) the caller lets a person sort by
     * @param array<array-key, mixed>|null $recordIds only these records, when given
     * @param bool $onlyArchived only the archived records (the archive of a list), whatever $includeArchived says
     * @param string|null $referenceField with $referenceRecord: only the records whose record@1 field of that key names
     *        that record (`record-<32 hex>`), an equality on the field's column of the витрина; both or neither
     * @param array<array-key, mixed>|null $alsoRecordIds with $text: the records whose text matches OR whose id is one
     *        of these (1–1000 record ids, duplicates folded), one condition, so the page and its total count the union;
     *        without $text: only these records. Every other narrowing ($recordIds, the filters, the reference, the
     *        state) still holds beside it
     * @param array<array-key, mixed>|null $referenceRecords with $referenceField, in the place of $referenceRecord: the
     *        records whose field names any of these (1–100 record ids, duplicates folded), and the page's
     *        $referenceCounts tells how many name each
     * @param DateTimeInterface|null $updatedFrom only the records whose current version was written at this moment or
     *        later (the `updated_at` a list answers), in any time zone, to the second
     * @param DateTimeInterface|null $updatedUntil and at this moment or earlier; either alone, or both
     * @param array<array-key, mixed> $alsoRelated up to four StorageRelatedRecords, in the same OR as $text and
     *        $alsoRecordIds: a record whose text matches, or whose id is named, or that has such a related record. One whose
     *        value does not fit its field finds nothing; one of a schema the caller may not read adds nothing, and the
     *        page names it ($skippedRelated)
     * @param array<array-key, mixed> $related up to four StorageRelatedRecords, each of which must hold beside everything
     *        else; one of a schema the caller may not read, or a value that does not fit its field, refuses the search
     */
    public function __construct(
        public string $schemaId,
        public ?string $text = null,
        public array $textFields = [],
        public array $filters = [],
        public array $sort = [],
        public array $sortable = [],
        public int $page = 1,
        public int $perPage = 20,
        public bool $includeArchived = false,
        public ?array $recordIds = null,
        public bool $onlyArchived = false,
        public ?string $referenceField = null,
        public ?string $referenceRecord = null,
        public ?array $alsoRecordIds = null,
        public ?array $referenceRecords = null,
        public ?DateTimeInterface $updatedFrom = null,
        public ?DateTimeInterface $updatedUntil = null,
        public array $alsoRelated = [],
        public array $related = [],
    ) {
    }
}
