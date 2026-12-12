<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Storage for synchronizer CSRF tokens (SEC-004).
 *
 * The `sessions` table has no payload column, and adding one would put a write on the hottest row in
 * the application for every form render. A separate table written once per session is the smaller,
 * cheaper change.
 */
final class CreateCsrfTokens extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0018';
    }

    public function description(): string
    {
        return 'Create the csrf_tokens table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE csrf_tokens (
                session_id VARBINARY(64) NOT NULL,
                purpose VARCHAR(32) NOT NULL,
                token CHAR(64) NOT NULL COLLATE utf8mb4_bin,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (session_id, purpose)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS csrf_tokens');
    }
}
