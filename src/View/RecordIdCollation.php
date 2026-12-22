<?php

declare(strict_types=1);

namespace Larena\Storage\View;

use Illuminate\Database\Connection;

/**
 * Record ids compared between a витрина and any other table on MySQL and MariaDB. The витрина keeps them in
 * utf8mb4_bin, the other tables in the collation of the database; compared across the two, MySQL cannot look an id up
 * in the other table's index (it reads the index by its first columns, or not at all), so every row of a list walks the
 * other table. Compared in the collation of the other column itself, its index answers. Record ids are lowercase, so
 * both collations find the same rows.
 */
final class RecordIdCollation
{
    /** @var array<string, string> the collation by `table.column`, read once; '' when it is not one of utf8mb4 */
    private array $collations = [];

    /**
     * The витрина's column in the collation of the other table's column, as SQL: what that column is compared with to
     * be looked up by its index. The витрина's column as it is where that changes nothing (SQLite; a column in another
     * character set, or unknown; one of utf8mb4_bin).
     */
    public function in(Connection $connection, string $viewColumn, string $table, string $column): string
    {
        $wrapped = $connection->getQueryGrammar()->wrap($viewColumn);
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $wrapped;
        }
        $collation = $this->collations[$table . '.' . $column] ??= self::read($connection, $table, $column);

        return in_array($collation, ['', 'utf8mb4_bin'], true) ? $wrapped : $wrapped . ' COLLATE ' . $collation;
    }

    private static function read(Connection $connection, string $table, string $column): string
    {
        $row = $connection->selectOne(
            'select collation_name as name from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [$connection->getTablePrefix() . $table, $column],
        );
        $name = is_object($row) ? array_values((array) $row)[0] ?? null : null;

        // A name to put in the statement: only what a collation of the витрина's character set is called.
        return is_string($name) && preg_match('/\Autf8mb4_[a-z0-9_]+\z/D', $name) === 1 ? $name : '';
    }
}
