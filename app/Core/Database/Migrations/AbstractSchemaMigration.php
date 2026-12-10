<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;

/**
 * Shared behaviour for schema migrations.
 *
 * DDL cannot go through a prepared statement on every supported engine, and `Connection`
 * exposes only parameterized `execute()`. So a schema migration uses the PDO-level `exec()`
 * when the connection offers it and falls back to `execute()` otherwise. There is nothing to
 * bind in a `CREATE TABLE`, so no injection surface is added by bypassing the prepared path.
 */
abstract class AbstractSchemaMigration implements Migration
{
    public function isReversible(): bool
    {
        return true;
    }

    /**
     * Run one DDL statement.
     */
    protected function statement(Connection $connection, string $sql): void
    {
        if (method_exists($connection, 'exec')) {
            /** @var callable(string): mixed $exec */
            $exec = [$connection, 'exec'];
            $exec($sql);

            return;
        }

        $connection->execute($sql);
    }

    /**
     * Run several DDL statements in order.
     *
     * @param list<string> $statements
     */
    protected function statements(Connection $connection, array $statements): void
    {
        foreach ($statements as $sql) {
            $this->statement($connection, $sql);
        }
    }
}
