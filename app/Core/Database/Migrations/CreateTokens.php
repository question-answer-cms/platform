<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Single-use, hashed, expiring bearers: verification, reset, email change, recovery, MCP.
 *
 * Only the SHA-256 of the token is stored, so the table cannot be used to forge a link.
 */
final class CreateTokens extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0009';
    }

    public function description(): string
    {
        return 'Create the tokens table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE tokens (
                id BIGINT UNSIGNED NOT NULL,
                token_hash BINARY(32) NOT NULL,
                purpose VARCHAR(24) NOT NULL COLLATE utf8mb4_bin,
                user_id BIGINT UNSIGNED NULL,
                secret_ref BINARY(16) NULL,
                expires_at DATETIME(6) NOT NULL,
                used_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY tokens_hash_unique (token_hash),
                KEY tokens_user_purpose (user_id, purpose),
                CONSTRAINT tokens_user_fk FOREIGN KEY (user_id)
                    REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT tokens_purpose_check CHECK (purpose IN (
                    'verify_email', 'reset_password', 'change_email', 'recovery', 'mcp_access'
                ))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS tokens');
    }
}
