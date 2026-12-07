<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * The tree of a structure read in parts, for an editor whose structure is bigger than one AdminRecordTreeReader::tree()
 * read: a record with the records above it, one level of the tree a page at a time, and how many records there are.
 * Rows are those of tree() — the current head of each record, read through the schema converter, drafts included —
 * with the same rights and the same narrowing for a person limited to spaces (the records of the area and the path
 * above them, a record of the path keeping its title, slug and state only). Nothing here is public.
 */
interface AdminRecordTreeLevels
{
    /**
     * How many records the structure holds, archived ones included, counted up to $atMost: whether one tree() read of
     * a limit takes them all is countUpTo(…, limit + 1) <= limit.
     */
    public function countUpTo(string $schemaId, string $actor, int $atMost): int;

    /**
     * A record and the records above it under the tree relation, the record first and the top last. Empty when the
     * record is not there or is not one the person reads.
     *
     * @return list<array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}>
     */
    public function lineage(string $schemaId, string $relationKey, string $actor, string $recordId): array;

    /**
     * The records right under $parentId (the records with no parent when null), in the tree's order — sibling order,
     * then record id; the top by record id — from $offset, at most $limit (1–2000); with $among, only those of them.
     * `total` counts the level as the person reads it; `has_children` names the rows that have records under them.
     *
     * @param list<string>|null $among
     * @return array{rows: list<array{record_id: string, parent_record_id: ?string, order_index: int, revision: int, schema_version: int, owner_ref: string, values: array<string, mixed>}>, has_children: list<string>, total: int}
     */
    public function level(string $schemaId, string $relationKey, string $actor, ?string $parentId, int $offset, int $limit, ?array $among = null): array;

    /**
     * The ids of the records above a record, top first, from its active tree edge's path: no values and no rights asked,
     * what a setting inherited along the tree needs. Empty for a record at the top or with no active edge.
     *
     * @return list<string>
     */
    public function ancestorIds(string $schemaId, string $relationKey, string $recordId): array;
}
