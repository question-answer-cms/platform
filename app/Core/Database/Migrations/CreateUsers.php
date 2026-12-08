<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Accounts. Identifiers are allocated by the application, not by the engine.
 *
 * `email` and `locale` are compared for identity, so they use `utf8mb4_bin`: equality then
 * behaves identically on MySQL and MariaDB instead of following a collation that differs
 * between them.
 */
final class CreateUsers extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0001';
    }

    public function description(): string
    {
        return 'Create the users table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE users (
                id BIGINT UNSIGNED NOT NULL,
                email VARCHAR(254) NOT NULL COLLATE utf8mb4_bin,
                display_name VARCHAR(100) NOT NULL,
                password_hash VARCHAR(255) NULL,
                status VARCHAR(16) NOT NULL,
                locale VARCHAR(35) NOT NULL COLLATE utf8mb4_bin,
                mfa_required TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY users_email_unique (email),
                CONSTRAINT users_status_check CHECK (status IN ('active', 'disabled', 'pending'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS users');
    }
}
