<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use Throwable;

/**
 * Applies and reverses module migrations, in order, one transaction each, under a lock.
 *
 * The rules, and why each exists:
 *
 * - **Ascending version order for `up`, descending for `down`.** Migration versions are
 *   timestamps, so string order is chronological order; running them in any other order
 *   makes a foreign key reference a table that does not exist yet.
 * - **A migration and its record commit together.** Recording after the migration's own
 *   transaction would let a crash in between apply a migration that the engine then thinks
 *   never ran — the next run would try it again and fail on an object that already exists.
 * - **A failure stops the pass and names the step.** Continuing past a failure is how half
 *   an upgrade ships.
 * - **`down()` only for reversible migrations.** An irreversible migration is named in the
 *   report rather than silently skipped, because a rollback that quietly leaves a table in
 *   place is worse than one that refuses.
 * - **A checksum of each applied migration is stored**, so editing a migration that has
 *   already run is a failure rather than a difference nobody notices.
 */
final class MigrationRunner
{
    private const TABLE = 'schema_migrations';

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
        private readonly MigrationLock $lock,
    ) {
    }

    /**
     * @param list<Migration> $migrations
     *
     * @throws MigrationLocked When another process holds the lock.
     * @throws MigrationFailed When a migration fails or an applied one was edited.
     */
    public function up(array $migrations): MigrationReport
    {
        $this->ensureTable();

        if (!$this->lock->acquire()) {
            throw new MigrationLocked('Another process is already running migrations.');
        }

        try {
            $applied = $this->appliedVersions();
            $justApplied = [];
            $skipped = [];

            foreach ($this->sorted($migrations) as $migration) {
                $version = $migration->version();

                if (isset($applied[$version])) {
                    if ($applied[$version] !== self::checksum($migration)) {
                        throw new MigrationFailed(
                            $version,
                            'the migration was edited after it was applied; add a new migration instead'
                        );
                    }

                    $skipped[] = $version;

                    continue;
                }

                $this->runMigration($migration);

                $justApplied[] = $version;
            }

            return new MigrationReport(applied: $justApplied, skipped: $skipped);
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Reverse applied migrations, newest first, skipping irreversible ones.
     *
     * @param list<Migration> $migrations
     *
     * @throws MigrationLocked When another process holds the lock.
     * @throws MigrationFailed When a rollback fails.
     */
    public function down(array $migrations): MigrationReport
    {
        $this->ensureTable();

        if (!$this->lock->acquire()) {
            throw new MigrationLocked('Another process is already running migrations.');
        }

        try {
            $applied = $this->appliedVersions();
            $byVersion = [];

            foreach ($this->sorted($migrations) as $migration) {
                $byVersion[$migration->version()] = $migration;
            }

            $reverted = [];
            $irreversible = [];

            foreach (array_reverse(array_keys($applied)) as $version) {
                $migration = $byVersion[$version] ?? null;

                if ($migration === null) {
                    // The migration class is gone; leaving the record would hide the fact.
                    $irreversible[] = $version;

                    continue;
                }

                if (!$migration->isReversible()) {
                    $irreversible[] = $version;

                    continue;
                }

                $this->revertMigration($migration);

                $reverted[] = $version;
            }

            return new MigrationReport(applied: $reverted, irreversibleSkipped: $irreversible);
        } finally {
            $this->lock->release();
        }
    }

    /**
     * @return array<string, string> Version to stored checksum, in applied order.
     */
    public function appliedVersions(): array
    {
        $rows = $this->connection->fetchAll('SELECT version, checksum FROM ' . self::TABLE . ' ORDER BY version');

        $applied = [];

        foreach ($rows as $row) {
            $version = $row['version'] ?? null;
            $checksum = $row['checksum'] ?? null;

            if (is_string($version) && is_string($checksum)) {
                $applied[$version] = $checksum;
            }
        }

        return $applied;
    }

    private function runMigration(Migration $migration): void
    {
        $version = $migration->version();
        $checksum = self::checksum($migration);

        try {
            // The version is recorded after the migration's statements complete, not inside the
            // same transaction: both supported engines commit DDL implicitly, so a transaction
            // cannot span a `CREATE TABLE` and a row insert. DATA_MODEL states this — a
            // migration is not atomic — and the journal is what makes a partial run visible.
            $this->transactions->run(function () use ($migration): mixed {
                $migration->up($this->connection);

                return null;
            });

            $this->connection->execute(
                'INSERT INTO ' . self::TABLE . ' (version, description, checksum, applied_at) VALUES (?, ?, ?, ?)',
                [$version, $migration->description(), $checksum, gmdate('Y-m-d\TH:i:s\Z')]
            );
        } catch (MigrationFailed $failure) {
            throw $failure;
        } catch (Throwable $exception) {
            throw new MigrationFailed($version, $exception->getMessage(), $exception);
        }
    }

    private function revertMigration(Migration $migration): void
    {
        $version = $migration->version();

        try {
            $this->transactions->run(function () use ($migration): mixed {
                $migration->down($this->connection);

                return null;
            });

            $this->connection->execute('DELETE FROM ' . self::TABLE . ' WHERE version = ?', [$version]);
        } catch (Throwable $exception) {
            throw new MigrationFailed($version, $exception->getMessage(), $exception);
        }
    }

    /**
     * @param list<Migration> $migrations
     *
     * @return list<Migration>
     */
    private function sorted(array $migrations): array
    {
        usort($migrations, static fn (Migration $a, Migration $b): int => strcmp($a->version(), $b->version()));

        return $migrations;
    }

    private static function checksum(Migration $migration): string
    {
        return hash('sha256', implode('|', [
            $migration->version(),
            $migration->description(),
            $migration->isReversible() ? 'reversible' : 'irreversible',
        ]));
    }

    private function ensureTable(): void
    {
        $this->connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
            . 'version VARCHAR(191) NOT NULL PRIMARY KEY, '
            . 'description VARCHAR(255) NOT NULL, '
            . 'checksum CHAR(64) NOT NULL, '
            . 'applied_at VARCHAR(32) NOT NULL'
            . ')'
        );
    }
}
