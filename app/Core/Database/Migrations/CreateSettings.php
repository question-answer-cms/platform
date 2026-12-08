<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Key/value settings for values that change at runtime.
 *
 * Compiled settings live in `storage/compiled/config.php`; this table is for the handful an
 * administrator changes between deploys.
 */
final class CreateSettings extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0012';
    }

    public function description(): string
    {
        return 'Create the settings table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE settings (
                `key` VARCHAR(128) NOT NULL COLLATE utf8mb4_bin,
                value JSON NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                updated_by BIGINT UNSIGNED NULL,
                PRIMARY KEY (`key`),
                CONSTRAINT settings_updated_by_fk FOREIGN KEY (updated_by)
                    REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS settings');
    }
}
