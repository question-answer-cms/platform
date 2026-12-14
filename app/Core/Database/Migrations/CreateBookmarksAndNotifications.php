<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Bookmarks, in-app notifications and per-type notification preferences (QA-010).
 *
 * A notification is a **row per recipient per event**, not a broadcast: opt-out is per user and per
 * type, and reading one is per user. The `notifications` row keeps `node_id` only, so visibility is
 * resolved at read time against `content_nodes` — a notification pointing at content that is no longer
 * public is filtered out, never served.
 */
final class CreateBookmarksAndNotifications extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0026';
    }

    public function description(): string
    {
        return 'Create bookmark, notification and preference tables';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            <<<'SQL'
                CREATE TABLE bookmarks (
                    user_id BIGINT UNSIGNED NOT NULL,
                    question_id BIGINT UNSIGNED NOT NULL,
                    created_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (user_id, question_id),
                    KEY bookmarks_question (question_id),
                    CONSTRAINT bookmarks_user_fk FOREIGN KEY (user_id)
                        REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT bookmarks_question_fk FOREIGN KEY (question_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE notifications (
                    id BIGINT UNSIGNED NOT NULL,
                    user_id BIGINT UNSIGNED NOT NULL,
                    type VARCHAR(32) NOT NULL COLLATE utf8mb4_bin,
                    node_id BIGINT UNSIGNED NOT NULL,
                    actor_id BIGINT UNSIGNED NULL,
                    created_at DATETIME(6) NOT NULL,
                    read_at DATETIME(6) NULL,
                    PRIMARY KEY (id),
                    KEY notifications_inbox (user_id, read_at, id),
                    KEY notifications_node (node_id),
                    CONSTRAINT notifications_user_fk FOREIGN KEY (user_id)
                        REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT notifications_node_fk FOREIGN KEY (node_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE,
                    CONSTRAINT notifications_actor_fk FOREIGN KEY (actor_id)
                        REFERENCES users (id) ON DELETE SET NULL,
                    CONSTRAINT notifications_type_check
                        CHECK (type IN ('answer', 'accepted', 'mention'))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE notification_preferences (
                    user_id BIGINT UNSIGNED NOT NULL,
                    type VARCHAR(32) NOT NULL COLLATE utf8mb4_bin,
                    enabled TINYINT(1) NOT NULL DEFAULT 1,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (user_id, type),
                    CONSTRAINT notification_preferences_user_fk FOREIGN KEY (user_id)
                        REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT notification_preferences_type_check
                        CHECK (type IN ('answer', 'accepted', 'mention'))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP TABLE IF EXISTS notification_preferences',
            'DROP TABLE IF EXISTS notifications',
            'DROP TABLE IF EXISTS bookmarks',
        ]);
    }
}
