<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * User to role links. A composite key makes a duplicate assignment impossible.
 */
final class CreateRoleUser extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0004';
    }

    public function description(): string
    {
        return 'Create the role_user link table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE role_user (
                user_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (user_id, role_id),
                KEY role_user_role (role_id),
                CONSTRAINT role_user_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT role_user_role_fk FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS role_user');
    }
}
