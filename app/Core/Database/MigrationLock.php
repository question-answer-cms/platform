<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use PDO;
use PDOException;

/**
 * A migration lock that lives in the database, so it works on shared hosting.
 *
 * MySQL's `GET_LOCK` would be simpler but is MySQL-only and session-scoped; an advisory
 * lock cannot survive the connection being the thing that died. A single-row table is
 * portable (MySQL, MariaDB and the SQLite used in tests), and because the primary key is
 * the lock, acquiring it is an `INSERT` that fails if somebody already holds it — no
 * read-then-write race.
 */
final class MigrationLock
{
    private const TABLE = 'schema_migration_lock';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function acquire(): bool
    {
        $this->ensureTable();

        try {
            $this->pdo->exec('INSERT INTO ' . self::TABLE . ' (id) VALUES (1)');

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    public function release(): void
    {
        $this->pdo->exec('DELETE FROM ' . self::TABLE . ' WHERE id = 1');
    }

    public function isHeld(): bool
    {
        $this->ensureTable();

        $statement = $this->pdo->query('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE id = 1');

        return $statement !== false && (int) $statement->fetchColumn() > 0;
    }

    /**
     * The lock table is created on first use, so an upgrade from a database that predates
     * the lock does not need a migration of its own to start migrating.
     */
    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (id INTEGER NOT NULL PRIMARY KEY)'
        );
    }
}
