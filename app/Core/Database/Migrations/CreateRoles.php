<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Roles. `key` is the string policy code compares against, so it is binary-collated.
 */
final class CreateRoles extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0002';
    }

    public function description(): string
    {
        return 'Create the roles table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE roles (
                id BIGINT UNSIGNED NOT NULL,
                `key` VARCHAR(64) NOT NULL COLLATE utf8mb4_bin,
                name VARCHAR(100) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY roles_key_unique (`key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS roles');
    }
}
