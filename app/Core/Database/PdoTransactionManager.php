<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use PDO;
use QuestionAnswer\Contracts\Database\TransactionManager;
use Throwable;

/**
 * Explicit transaction boundaries with savepoints for nesting.
 *
 * A nested `run()` becomes a savepoint rather than a second `BEGIN`, because MySQL and
 * SQLite both treat a nested `BEGIN` as an error and silently committing the outer
 * transaction would break the caller's atomicity. Rolling back an inner block therefore
 * rolls back only the inner work, which is what lets one failing write be caught and
 * recovered inside a larger unit of work.
 *
 * Savepoint names come from the nesting depth, never from input, so the generated SQL is
 * not injectable.
 */
final class PdoTransactionManager implements TransactionManager
{
    private int $level = 0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(callable $callback): mixed
    {
        $savepoint = 'qa_sp_' . ($this->level + 1);

        if ($this->level === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }

        $this->level++;

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $this->level--;

            if ($this->level === 0) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } else {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            }

            throw $exception;
        }

        $this->level--;

        if ($this->level === 0) {
            // A statement that the engine commits implicitly — DDL on MySQL and MariaDB — ends
            // the transaction underneath us. Committing again would throw "There is no active
            // transaction", so the close is conditional. This is why a DDL migration is not
            // atomic on those engines, as DATA_MODEL states.
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }

        return $result;
    }

    public function nestingLevel(): int
    {
        return $this->level;
    }
}
