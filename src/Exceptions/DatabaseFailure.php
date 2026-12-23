<?php

declare(strict_types=1);

namespace Larena\Storage\Exceptions;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * What a failure of the database is, the one place of the package that decides it: by the SQLSTATE and the driver's own
 * code (MySQL and MariaDB, SQLite, and the SQLSTATEs PostgreSQL shares), never by the words of a query. A
 * QueryException's message carries the query with its values in it, and a value may hold any word.
 *
 * As an exception it is the failure without the query: the codes, the place it was thrown at and the driver's words where
 * they hold no value. A refusal of Storage carries this one as its cause (StorageRejected), so no log of it holds values.
 *
 * @internal
 */
final class DatabaseFailure extends PDOException
{
    /** Laravel left the transaction's level without returning to its savepoint: what that level wrote is still there. */
    private bool $levelLeft = false;

    private const MYSQL_BUSY = [
        1020, // the record has changed since it was read (MariaDB)
        1205, // a wait for a lock ran out
        1213, // a deadlock
        1614, // a deadlock of an XA transaction
        3572, // NOWAIT
    ];

    /** Another change holds what this one needs: a deadlock, a wait for a lock that ran out, a locked database. */
    public static function isBusy(Throwable $failure): bool
    {
        $found = self::read($failure);
        if ($found === null) {
            return false;
        }

        return in_array($found['state'], ['40001', '40P01', '55P03'], true)
            || in_array($found['code'], self::MYSQL_BUSY, true)
            || in_array(self::sqlite($found), [5, 6], true);
    }

    /** A value two rows may not share. */
    public static function isUnique(Throwable $failure): bool
    {
        $found = self::read($failure);
        if ($found === null) {
            return false;
        }

        return $found['state'] === '23505' || in_array($found['code'], [1062, 1586], true)
            // SQLite has one code for every constraint, unless extended codes are on; its words name the kind.
            || in_array($found['code'], [1555, 2067], true)
            || (self::sqlite($found) === 19 && str_starts_with($found['words'], 'UNIQUE constraint failed:'));
    }

    /** A constraint of the table: a unique key, a foreign one, a value that must be there, a check. */
    public static function isConstraint(Throwable $failure): bool
    {
        $found = self::read($failure);

        return $found !== null && (str_starts_with($found['state'], '23') || in_array($found['code'], [1062, 1586, 3819, 4025], true)
            || self::sqlite($found) === 19);
    }

    /** The database did not take the data itself: too long, out of range (SQLSTATE 22), a constraint (23). */
    public static function isData(Throwable $failure): bool
    {
        $found = self::read($failure);

        return $found !== null && in_array(substr($found['state'], 0, 2), ['22', '23'], true);
    }

    /** The time a statement was given ran out: MySQL 3024, MariaDB 1969. */
    public static function isTimeout(Throwable $failure): bool
    {
        return in_array(self::read($failure)['code'] ?? 0, [3024, 1969], true);
    }

    /** Whether a transaction inside a larger one ended without its writes taken back, whatever the failure was. */
    public static function leftLevel(Throwable $failure): bool
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DeadlockException || ($cause instanceof self && $cause->levelLeft)) {
                return true;
            }
        }

        return false;
    }

    /** The failure as it may be kept and logged: itself when no query is in it. */
    public static function withoutQuery(Throwable $failure): Throwable
    {
        for ($cause = $failure; $cause !== null && !$cause instanceof self; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                return self::of($failure, $cause);
            }
        }

        return $failure;
    }

    /** The words of a failure for a log or an answer: without a query and its values. */
    public static function words(Throwable $failure): string
    {
        return self::withoutQuery($failure)->getMessage();
    }

    private static function of(Throwable $failure, PDOException $thrown): self
    {
        $found = self::read($failure) ?? ['state' => '', 'code' => 0, 'words' => ''];
        $words = match (true) {
            self::isBusy($failure), self::isTimeout($failure),
            // A table or a column that is not there, and SQLite's words about a constraint, name the schema only.
            in_array($found['state'], ['42S02', '42S22', '42P01', '42703'], true),
            preg_match('/\A(no such (table|column): |(UNIQUE|NOT NULL|CHECK|FOREIGN KEY) constraint failed)/', $found['words']) === 1 => $found['words'],
            default => '',
        };
        $hidden = new self(rtrim('SQLSTATE[' . ($found['state'] === '' ? 'HY000' : $found['state']) . ']: ' . $found['code'] . ' ' . $words));
        $hidden->code = $found['state'] === '' ? 0 : $found['state'];
        $hidden->errorInfo = [$found['state'], $found['code'], $words];
        $hidden->file = $thrown->getFile();
        $hidden->line = $thrown->getLine();
        $hidden->levelLeft = self::leftLevel($failure);

        return $hidden;
    }

    /** @param array{state: string, code: int, words: string} $found the primary code of SQLite, or 0 for another database */
    private static function sqlite(array $found): int
    {
        // MySQL's and MariaDB's codes begin at 1000; PostgreSQL's driver says 7 with a SQLSTATE of its own.
        return $found['code'] > 0 && $found['code'] < 1000 && in_array($found['state'], ['', 'HY000', '23000'], true) ? $found['code'] & 0xFF : 0;
    }

    /**
     * What the driver said of the failure, or of the one that caused it; null when no database is in it.
     *
     * @return array{state: string, code: int, words: string}|null
     */
    private static function read(Throwable $failure): ?array
    {
        $driver = null;
        $deadlock = false;
        $seen = false;
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            $seen = $seen || $cause instanceof PDOException;
            if ($cause instanceof QueryException || $cause instanceof DeadlockException) {
                // Laravel's own: the codes and the words are those of its cause.
                $deadlock = $deadlock || ($cause instanceof DeadlockException && $cause->getPrevious() === null);
            } elseif ($cause instanceof PDOException) {
                $driver = $cause;
            }
        }
        if ($driver === null) {
            return $seen ? ['state' => $deadlock ? '40001' : '', 'code' => 0, 'words' => ''] : null;
        }
        $info = $driver->errorInfo;
        if (is_array($info) && ($info[0] ?? '') !== '') {
            return ['state' => (string) $info[0], 'code' => (int) ($info[1] ?? 0), 'words' => (string) ($info[2] ?? '')];
        }
        // No codes beside it: the driver's message begins with them, «SQLSTATE[40001]: Serialization failure: 1213 …».
        if (preg_match('/\ASQLSTATE\[(\w{5})\](?: \[\d+\])?: (?:[A-Za-z ]+: )?(\d+) (.*)\z/s', $driver->getMessage(), $said) === 1) {
            return ['state' => $said[1], 'code' => (int) $said[2], 'words' => $said[3]];
        }
        $code = (string) $driver->getCode();

        return ['state' => preg_match('/\A[0-9A-Z]{5}\z/', $code) === 1 ? $code : '', 'code' => 0, 'words' => ''];
    }
}
