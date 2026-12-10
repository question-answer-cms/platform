<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Immutable revision history: the body of a node over time (SEC-D-03).
 */
final class CreateContentRevisions extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0007';
    }

    public function description(): string
    {
        return 'Create the content_revisions table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE content_revisions (
                id BIGINT UNSIGNED NOT NULL,
                node_id BIGINT UNSIGNED NOT NULL,
                body_blocks JSON NOT NULL,
                editor_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY content_revisions_history (node_id, created_at),
                CONSTRAINT content_revisions_node_fk FOREIGN KEY (node_id)
                    REFERENCES content_nodes (id) ON DELETE CASCADE,
                CONSTRAINT content_revisions_editor_fk FOREIGN KEY (editor_id)
                    REFERENCES users (id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS content_revisions');
    }
}
