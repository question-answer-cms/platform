<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Repository;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Base for write-model repositories.
 *
 * A repository is the only place that knows a table's columns; callers hand it values and
 * get a result, never SQL. Two rules live here rather than in each repository:
 *
 * - **Writes run inside a transaction boundary.** `transaction()` is the only way to write,
 *   so a repository cannot accidentally leave a half-applied change behind.
 * - **No dynamic SQL from caller input.** Every statement is a constant string with bound
 *   parameters (SEC-C-01); identifiers never come from arguments.
 */
abstract class WriteRepository
{
    public function __construct(
        protected readonly Connection $connection,
        protected readonly TransactionManager $transactions,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    protected function transaction(callable $work): mixed
    {
        return $this->transactions->run($work);
    }

    /**
     * UTC timestamp in the format the schema stores.
     */
    protected function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
