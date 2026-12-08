<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Every authored node, with the thread invariant's columns and the index plan.
 *
 * `UNIQUE (root_id, depth, id)` is the index the 500-node thread load depends on: it makes
 * "all nodes under this root, ordered by depth" one range scan rather than a filesort.
 * The `current_revision_id` foreign key is added by `0013` because it points at a table this
 * migration does not create.
 */
final class CreateContentNodes extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0006';
    }

    public function description(): string
    {
        return 'Create the content_nodes table with its thread indexes';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE content_nodes (
                id BIGINT UNSIGNED NOT NULL,
                type VARCHAR(16) NOT NULL,
                parent_id BIGINT UNSIGNED NULL,
                root_id BIGINT UNSIGNED NOT NULL,
                depth TINYINT UNSIGNED NOT NULL,
                author_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL,
                visibility VARCHAR(16) NOT NULL,
                locale VARCHAR(35) NOT NULL COLLATE utf8mb4_bin,
                translation_group_id BINARY(16) NULL,
                current_revision_id BIGINT UNSIGNED NULL,
                body_text MEDIUMTEXT NOT NULL,
                published_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                deleted_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY content_nodes_thread (root_id, depth, id),
                KEY content_nodes_parent (parent_id),
                KEY content_nodes_public (status, visibility, published_at),
                KEY content_nodes_list (type, status, published_at),
                KEY content_nodes_author (author_id),
                KEY content_nodes_translation (translation_group_id),
                CONSTRAINT content_nodes_parent_fk FOREIGN KEY (parent_id)
                    REFERENCES content_nodes (id) ON DELETE RESTRICT,
                CONSTRAINT content_nodes_author_fk FOREIGN KEY (author_id)
                    REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT content_nodes_type_check
                    CHECK (type IN ('question', 'answer', 'clarification', 'comment')),
                CONSTRAINT content_nodes_depth_check CHECK (depth <= 6),
                CONSTRAINT content_nodes_status_check
                    CHECK (status IN ('draft', 'published', 'moderated', 'deleted')),
                CONSTRAINT content_nodes_visibility_check
                    CHECK (visibility IN ('public', 'unlisted', 'private'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS content_nodes');
    }
}
