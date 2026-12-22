<?php

declare(strict_types=1);

namespace Larena\Storage\View;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Larena\Storage\Exceptions\StorageRejected;

/**
 * A query of record ids a package gives a search (StorageRecordSearchQuery `within`, `without`), as a condition on the
 * витрина's rows. The query goes into the statement as its builder compiles it, its values as bindings; no text of a
 * statement is taken from anyone.
 */
final readonly class RecordIdSubquery
{
    /** The query is on another connection than the search. */
    public const CONNECTION_INVALID = 'storage_record_search_subquery_connection_invalid';
    /** The query does not select exactly one named column. */
    public const COLUMN_INVALID = 'storage_record_search_subquery_column_invalid';

    private const LISTED = 'listed';

    private function __construct(
        private Builder $query,
        /** The column as the query answers it: its alias, or its name. */
        private string $answered,
        /** The table and the column it is read from, when the query says; else null. */
        private ?string $table,
        private string $column,
    ) {
    }

    /** @throws StorageRejected */
    public static function of(Builder $query, Connection $connection): self
    {
        $read = self::column($query, $connection);
        // Every arm of a union answers one column too; the first one names it.
        foreach ($query->unions ?? [] as $arm) {
            $arm = is_array($arm) ? ($arm['query'] ?? null) : null;
            if (!$arm instanceof Builder) {
                throw new StorageRejected(self::COLUMN_INVALID);
            }
            self::of($arm, $connection);
        }

        return new self($query->clone(), $read['answered'], $read['table'], $read['column']);
    }

    /**
     * Only the rows whose record is among the query's ($among), or is not. By EXISTS, never IN: a NULL the query
     * answers equals no record, so it is no reason for «not among» to lose every row, and an id answered twice lists
     * its record once.
     */
    public function narrow(Builder $where, Connection $connection, RecordIdCollation $collations, bool $among): void
    {
        $listed = self::LISTED . '.' . $this->answered;
        $record = StorageViewQuery::ALIAS . '.record_id';
        $indexed = $this->table === null ? null : $collations->in($connection, $record, $this->table, $this->column);
        $where->whereExists(function (Builder $exists) use ($connection, $listed, $record, $indexed): void {
            $grammar = $connection->getQueryGrammar();
            // The exact comparison, by which a few ids are looked up in the витрина's own primary key…
            $exists->selectRaw('1')->fromSub($this->query, self::LISTED)->whereColumn($listed, '=', $record);
            if ($indexed !== null && $indexed !== $grammar->wrap($record)) {
                // …and the same one in the collation of the query's column, by which a row is looked up in its index.
                $exists->whereRaw($grammar->wrap($listed) . ' = ' . $indexed);
            }
        }, 'and', !$among);
    }

    /** @return array{answered: string, table: ?string, column: string} */
    private static function column(Builder $query, Connection $connection): array
    {
        if ($query->getConnection() !== $connection) {
            throw new StorageRejected(self::CONNECTION_INVALID);
        }
        $columns = $query->columns ?? [];
        $column = count($columns) === 1 ? array_values($columns)[0] : null;
        // A raw expression may hold several columns, and «*» is however many the table has.
        if (!is_string($column)
            || preg_match('/\A(?:([A-Za-z_][A-Za-z0-9_]*)\.)?([A-Za-z_][A-Za-z0-9_]*)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\z/iD', $column, $named) !== 1) {
            throw new StorageRejected(self::COLUMN_INVALID);
        }

        return ['answered' => $named[3] ?? $named[2], 'table' => self::table($query, $named[1]), 'column' => $named[2]];
    }

    /** The table a column of the query is read from: the one its qualifier names, or the only one there is. */
    private static function table(Builder $query, string $qualifier): ?string
    {
        $joins = $query->joins ?? [];
        foreach ([$query->from, ...array_map(static fn (object $join): mixed => $join->table ?? null, $joins)] as $table) {
            if (!is_string($table) || preg_match('/\A([A-Za-z0-9_]+)(?:\s+as\s+([A-Za-z0-9_]+))?\z/iD', $table, $named) !== 1) {
                continue;
            }
            if ($qualifier === ($named[2] ?? $named[1]) || ($qualifier === '' && $joins === [])) {
                return $named[1];
            }
        }

        return null;
    }
}
