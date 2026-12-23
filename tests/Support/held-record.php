<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * What another change that holds the record does to a write, on SQLite, which has no row locks: once $armed names a query
 * (its beginning), the database gives up on the $nth of them. A deadlock rolls the transaction back whole, its
 * savepoints with it; a wait that ran out leaves it as it stands. Disarmed by the failure.
 */
final class HeldRecord
{
    private string $query = '';
    private int $left = 0;
    private bool $deadlock = true;
    public int $failed = 0;

    public function __construct(private readonly Connection $connection)
    {
        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
            if ($this->left === 0 || !str_starts_with($query, $this->query) || --$this->left > 0) {
                return;
            }
            $this->failed++;
            if ($this->deadlock && $connection->getPdo()->inTransaction()) {
                $connection->getPdo()->rollBack();
            }
            throw new QueryException((string) $connection->getName(), $query, $bindings, new PDOException($this->deadlock
                ? 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'
                : 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
        });
    }

    /**
     * Runs $write with the failure armed, both ways, and gives each answer to $check.
     *
     * @param Closure(): mixed $write
     * @param Closure(mixed, string): void $check
     */
    public function during(string $query, Closure $write, Closure $check, int $nth = 1): void
    {
        foreach (['a deadlock' => true, 'a wait that ran out' => false] as $how => $deadlock) {
            [$this->query, $this->left, $this->deadlock, $before] = [$query, $nth, $deadlock, $this->failed];
            $answer = $write();
            $this->left = 0;
            if ($this->failed !== $before + 1) {
                throw new RuntimeException($how . ' never came: ' . $query . ' ' . json_encode($answer, JSON_UNESCAPED_UNICODE));
            }
            if ($this->connection->transactionLevel() !== 0) {
                throw new RuntimeException($how . ': the connection is left inside a transaction');
            }
            $check($answer, $how);
        }
    }
}
