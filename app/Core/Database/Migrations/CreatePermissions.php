<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Permission keys the `Authorizer` policies check.
 */
final class CreatePermissions extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0003';
    }

    public function description(): string
    {
        return 'Create the permissions table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE permissions (
                id BIGINT UNSIGNED NOT NULL,
                `key` VARCHAR(128) NOT NULL COLLATE utf8mb4_bin,
                PRIMARY KEY (id),
                UNIQUE KEY permissions_key_unique (`key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS permissions');
    }
}
