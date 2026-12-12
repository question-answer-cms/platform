<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Idle expiry for sessions (SEC-002).
 *
 * The released `sessions` table carries `absolute_expires_at` but not an idle deadline, and the
 * `SessionStore` contract takes both. Adding the column is the smallest change that lets a store
 * honour the contract without re-deriving the idle window from `last_seen_at` and a configuration
 * value it does not know.
 *
 * Existing rows are backfilled from `last_seen_at`, so a session created before this migration keeps
 * its behaviour rather than immediately becoming invalid.
 */
final class AddSessionsIdleExpiry extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0016';
    }

    public function description(): string
    {
        return 'Add an idle expiry to sessions';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE sessions ADD COLUMN idle_expires_at DATETIME(6) NULL AFTER last_seen_at',
            'UPDATE sessions SET idle_expires_at = last_seen_at WHERE idle_expires_at IS NULL',
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'ALTER TABLE sessions DROP COLUMN idle_expires_at');
    }
}
