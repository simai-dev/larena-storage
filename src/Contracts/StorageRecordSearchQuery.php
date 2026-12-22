<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use DateTimeInterface;
use Illuminate\Database\Query\Builder;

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
     *        of these (1–200 record ids, duplicates folded), one condition, so the page and its total count the union;
     *        without $text: only these records. Every other narrowing ($recordIds, the filters, the reference, the
     *        state) still holds beside it
     * @param array<array-key, mixed>|null $referenceRecords with $referenceField, in the place of $referenceRecord: the
     *        records whose field names any of these (1–100 record ids, duplicates folded), and the page's
     *        $referenceCounts tells how many name each
     * @param DateTimeInterface|null $updatedFrom only the records whose current version was written at this moment or
     *        later (the `updated_at` a list answers), in any time zone, to the second
     * @param DateTimeInterface|null $updatedUntil and at this moment or earlier; either alone, or both
     * @param Builder|null $within only the records whose id is among those this query answers: a query of the package's
     *        own code, on the search's connection (VersionedStorage::connection()), selecting one named column of record
     *        ids (`select('client_record_id')`; no raw expression). It narrows beside every other condition, its values
     *        stay bindings, and it is not changed. A package offers it to no request: PHP code alone builds it. Storage
     *        asks no right on what the query reads: it must not tell the person anything they have no right to, and
     *        the package sees to that (StorageRecordSearch)
     * @param Builder|null $without only the records whose id is not among those this query answers, by the same rules; a
     *        NULL among them is left out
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
        public ?Builder $within = null,
        public ?Builder $without = null,
    ) {
    }
}
