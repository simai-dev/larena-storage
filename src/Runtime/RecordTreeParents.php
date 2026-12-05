<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\Connection;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Enums\RelationStatus;

/**
 * Where records stand in their storage's tree, as a menu of a data tree reads it (model of the site, block 3: «Меню» from
 * a storage's tree, such as a catalog's sections): each record's parent and its place among its siblings, from the active
 * `tree_parent` edges, in one query. Only the records asked about are read: the caller has already read them as the
 * visitor may (a public list), so nothing here opens a record; a parent is an id only.
 *
 * A record with no edge, or with an edge to itself, stands at the top. A record in two trees of its storage (two tree
 * relations) stands where its first relation key puts it.
 */
final readonly class RecordTreeParents
{
    /** The most records asked at once: a menu of more is no menu. */
    public const LIMIT = 500;

    public function __construct(private Connection $database)
    {
    }

    /**
     * @param list<string> $recordIds
     * @return array<string, array{parent: ?string, order: int}> by record, every record asked about
     */
    public function of(array $recordIds): array
    {
        $recordIds = array_slice(array_values(array_unique(array_filter($recordIds, static fn (mixed $id): bool => is_string($id) && $id !== ''))), 0, self::LIMIT);
        $places = [];
        foreach ($recordIds as $recordId) {
            $places[$recordId] = ['parent' => null, 'order' => 0];
        }
        if ($recordIds === []) {
            return $places;
        }
        $seen = [];
        foreach ($this->database->table(DatabaseRecordRelations::TABLE)
            ->whereIn('from_record_id', $recordIds)
            ->where('kind', RelationKind::TreeParent->value)
            ->where('status', RelationStatus::Active->value)
            ->orderBy('relation_key')
            ->get(['from_record_id', 'to_record_id', 'order_index']) as $edge) {
            $child = (string) $edge->from_record_id;
            if (isset($seen[$child])) {
                continue;
            }
            $seen[$child] = true;
            $parent = (string) $edge->to_record_id;
            $places[$child] = ['parent' => $parent === $child ? null : $parent, 'order' => (int) $edge->order_index];
        }

        return $places;
    }
}
