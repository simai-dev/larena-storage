<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * Pages of a package schema's current records, searched, filtered and sorted in SQL on the schema's витрина: the same
 * engine as the admin's storage lists (StorageViewQueryCompiler, StorageViewCounter), for schemas a package registers
 * through VersionedStorage (B1 of larena-server-registration#22: the server's «Clients»).
 *
 * - Text: a part of the text (case does not matter) in any of the fields the query names (`textFields`, string and
 *   text fields that are not encrypted, at most 8).
 * - Filters: the admin lists' operators by field type (StorageRecordQueryNormalizer: eq, in, contains, starts_with,
 *   gt, gte, lt, lte, between).
 * - Sort: up to three keys, each one of the fields the query allows (`sortable`; `_created_at` sorts by creation);
 *   the record id breaks ties.
 * - Page number and the total: exact up to StorageViewCounter::THRESHOLD matched records, the database's estimate
 *   above it on MySQL (`totalExact` says which).
 * - `recordIds` narrows to the given records (at most 500): the second step of a search by the fields of related
 *   records (find the legal entities by INN, then their clients).
 * - `referenceField` and `referenceRecord` narrow to the records whose record@1 field names that record (the records
 *   of a client, by its legal entities' or contacts' field): an equality filter like the admin's related lists, on the
 *   field's indexed column of the витрина.
 * - `within` and `without` narrow to the records whose id is, or is not, among those a query of the package's own
 *   answers (its table of licences names their clients): one statement, so neither side has a limit of ids, and the
 *   page, the total and `referenceCounts` are of the narrowed list. Refused on another connection
 *   (storage_record_search_subquery_connection_invalid) and with anything but one named column
 *   (storage_record_search_subquery_column_invalid), after the rights. The search asks the person's rights on the
 *   records alone, never on what the query reads, so the query must not disclose what the person has no right to:
 *   the list, its total and its counts are knowledge too («how many clients have a licence»). The package sees to it:
 *   it asks its own right before it gives the search such a query.
 * - Archived records are left out; `includeArchived` takes them in, `onlyArchived` reads them alone (the archive).
 *
 * Needs `storage.record.list` and `storage.record.read` (a page carries the records' values as stored, every
 * visibility). While the schema's витрина is not ready a small schema gets it in the call; a large one is refused
 * with storage_record_search_not_ready and its build is queued.
 */
interface StorageRecordSearch
{
    public function search(StorageRecordSearchQuery $query, string $actor): StorageRecordSearchPage;
}
