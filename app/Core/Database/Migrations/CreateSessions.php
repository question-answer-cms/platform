<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Sessions. The primary key is a hash of the session id, so a stolen database row cannot be
 * replayed as a cookie value.
 */
final class CreateSessions extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0008';
    }

    public function description(): string
    {
        return 'Create the sessions table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE sessions (
                id VARBINARY(32) NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                state VARCHAR(16) NOT NULL,
                device_summary VARCHAR(255) NULL,
                created_at DATETIME(6) NOT NULL,
                last_seen_at DATETIME(6) NOT NULL,
                absolute_expires_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY sessions_user (user_id),
                KEY sessions_expiry (absolute_expires_at),
                CONSTRAINT sessions_user_fk FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT sessions_state_check
                    CHECK (state IN ('pending_mfa', 'authenticated'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS sessions');
    }
}
