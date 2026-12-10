<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Append-only audit trail.
 *
 * There is no update or delete path in the application; retention is a log-rotation concern
 * (`LOG-003`), not a row-delete one. `ip_hash` is a hash because the raw address is personal
 * data that the trail does not need.
 */
final class CreateAuditEvents extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0011';
    }

    public function description(): string
    {
        return 'Create the audit_events table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE audit_events (
                id BIGINT UNSIGNED NOT NULL,
                occurred_at DATETIME(6) NOT NULL,
                actor_id BIGINT UNSIGNED NULL,
                action VARCHAR(64) NOT NULL COLLATE utf8mb4_bin,
                target_type VARCHAR(32) NULL COLLATE utf8mb4_bin,
                target_id BIGINT UNSIGNED NULL,
                request_id VARCHAR(64) NULL COLLATE utf8mb4_bin,
                ip_hash BINARY(32) NULL,
                details JSON NOT NULL,
                PRIMARY KEY (id),
                KEY audit_events_retention (occurred_at),
                KEY audit_events_target (target_type, target_id, occurred_at),
                CONSTRAINT audit_events_actor_fk FOREIGN KEY (actor_id)
                    REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS audit_events');
    }
}
