<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use ArrayObject;
use Closure;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\ConnectionInterface;
use Larena\Storage\Exceptions\DatabaseFailure;
use Larena\Storage\Exceptions\StorageRejected;
use PDOException;
use Throwable;

/**
 * A write made of other writes, each in a transaction of its own inside it. When the database gives up a lock (a
 * deadlock, a wait that ran out), what was written so far is no longer whole: MySQL has rolled the outermost
 * transaction back, or left it with half of a write. Such a failure ends every transaction up to the outermost one,
 * whatever refusal it was turned into on the way, and nobody in between goes on after it.
 *
 * @internal
 */
final class StorageTransaction
{
    /** Nothing was written: another change holds what this one needs. The same request may be sent again as it is. */
    public const BUSY = 'storage_record_busy';

    /**
     * Runs a write for whoever answers a person or a caller: a failure that ended its transaction is a refusal of its
     * own, BUSY, with the failure as its cause; any other is thrown as it is.
     *
     * @template T
     * @param Closure(): T $write
     * @return T
     */
    public static function told(Closure $write): mixed
    {
        try {
            return $write();
        } catch (Throwable $failure) {
            throw self::lost($failure) === null ? $failure : new StorageRejected(self::BUSY, $failure);
        }
    }

    /**
     * One transaction. A failure of the database reaches the connection as what it is, also from within a refusal, so
     * the connection leaves this level instead of returning to a savepoint that is gone; the caller is told what the
     * write itself was told.
     *
     * @template T
     * @param Closure(): T $write
     * @return T
     */
    public static function run(ConnectionInterface $database, Closure $write): mixed
    {
        /** @var ArrayObject<int, Throwable> $told */
        $told = new ArrayObject();
        try {
            return self::write($database, static function () use ($write, $told): mixed {
                try {
                    return $write();
                } catch (Throwable $failure) {
                    $lost = self::lost($failure);
                    if ($lost === null) {
                        throw $failure;
                    }
                    $told[0] = $failure;
                    throw $lost;
                }
            });
        } catch (PDOException $failure) {
            throw $told[0] ?? $failure;
        }
    }

    /**
     * One transaction, as the connection runs it. Laravel knows a deadlock by the words of the failure, and those of a
     * query hold its values: a failure that only reads like one is shown to it without them, so a transaction inside a
     * larger one takes its writes back as after any other failure.
     *
     * @template T
     * @param Closure(): T $write
     * @return T
     */
    public static function write(ConnectionInterface $database, Closure $write): mixed
    {
        /** @var ArrayObject<int, Throwable> $told */
        $told = new ArrayObject();
        try {
            return $database->transaction(static function () use ($write, $told): mixed {
                try {
                    return $write();
                } catch (Throwable $failure) {
                    if (self::lost($failure) !== null || !(new ConcurrencyErrorDetector())->causedByConcurrencyError($failure)) {
                        throw $failure;
                    }
                    $told[0] = $failure;
                    throw DatabaseFailure::withoutQuery($failure);
                }
            });
        } catch (DatabaseFailure $failure) {
            throw $told[0] ?? $failure;
        }
    }

    /** The failure of the database that ended the transaction, as itself or as the cause of a refusal; null for any other. */
    public static function lost(Throwable $failure): ?PDOException
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException && DatabaseFailure::isBusy($cause)) {
                return $cause;
            }
        }

        return null;
    }

    /**
     * Asked where a failure is let pass: inside a transaction the one that ended it is not, nor the one after which a
     * transaction within it was left with its writes in place.
     */
    public static function assertStands(ConnectionInterface $database, Throwable $failure): void
    {
        if ($database->transactionLevel() > 0 && (self::lost($failure) !== null || DatabaseFailure::leftLevel($failure))) {
            throw $failure;
        }
    }
}
