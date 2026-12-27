<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\Connection;
use Larena\Storage\Contracts\PublicationState;

/**
 * The version of one published projection entry: the newest log row of its
 * publication plus the newest localized value of the record in its locale, of any
 * revision. Each id only grows within its own table, so the sum grows on every
 * publication transition (a newer revision included) and every localized value
 * written. Reads and publication observers report the same number.
 */
final class ProjectionVersion
{
    public static function of(Connection $connection, string $schemaId, string $recordId, string $scopeRef, string $locale): int
    {
        $transition = (int) $connection->table(DatabasePublicationLifecycle::LOG_TABLE)
            ->where('publication_id', PublicationState::identity($schemaId, $recordId, $scopeRef, $locale))
            ->max('id');
        $localized = 0;
        if (KnownTables::has($connection, 'larena_storage_localized_values')) {
            $localized = (int) $connection->table('larena_storage_localized_values')
                ->where('schema_id', $schemaId)
                ->where('record_id', $recordId)
                ->where('locale', $locale)
                ->max('id');
        }

        return max(1, $transition + $localized);
    }

    /**
     * of() for publications of one storage, in their order, given the last transition of each.
     *
     * @param list<array{state: PublicationState, transition: int}> $published
     * @return list<int>
     */
    public static function together(Connection $connection, string $schemaId, array $published): array
    {
        $localized = [];
        if ($published !== [] && KnownTables::has($connection, 'larena_storage_localized_values')) {
            foreach ($connection->table('larena_storage_localized_values')
                ->where('schema_id', $schemaId)
                ->whereIn('record_id', array_values(array_unique(array_map(static fn (array $one): string => $one['state']->recordId, $published))))
                ->groupBy('record_id', 'locale')
                ->selectRaw('record_id, locale, max(id) as last_id')
                ->get() as $row) {
                $localized[$row->record_id . '|' . $row->locale] = (int) $row->last_id;
            }
        }

        return array_map(static fn (array $one): int => max(1, $one['transition'] + ($localized[$one['state']->recordId . '|' . $one['state']->locale] ?? 0)), $published);
    }
}
