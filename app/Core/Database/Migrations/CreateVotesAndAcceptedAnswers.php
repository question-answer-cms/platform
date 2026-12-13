<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Votes, scores and the accepted answer (QA-006).
 *
 * Two facts are enforced by the schema rather than by this task's service:
 *
 * - **One vote per user per node** is a unique key, so a duplicate is a database error rather than a
 *   race the application has to win.
 * - **A score is a column, not a `SUM`** — a listing cannot afford the aggregate, and the service
 *   changes it in the same transaction as the vote.
 *
 * `accepted_answer_id` is a self-reference with `ON DELETE SET NULL`: deleting the accepted answer
 * un-accepts it rather than leaving a dangling pointer.
 */
final class CreateVotesAndAcceptedAnswers extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0024';
    }

    public function description(): string
    {
        return 'Create votes and add score and accepted answer';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes ADD COLUMN score INT NOT NULL DEFAULT 0 AFTER answer_count',
            'ALTER TABLE content_nodes ADD COLUMN accepted_answer_id BIGINT UNSIGNED NULL AFTER score',
            'ALTER TABLE content_nodes ADD CONSTRAINT content_nodes_accepted_answer_fk '
            . 'FOREIGN KEY (accepted_answer_id) REFERENCES content_nodes (id) ON DELETE SET NULL',
            <<<'SQL'
                CREATE TABLE votes (
                    id BIGINT UNSIGNED NOT NULL,
                    node_id BIGINT UNSIGNED NOT NULL,
                    user_id BIGINT UNSIGNED NOT NULL,
                    value TINYINT NOT NULL,
                    created_at DATETIME(6) NOT NULL,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY votes_node_user (node_id, user_id),
                    KEY votes_user (user_id),
                    CONSTRAINT votes_node_fk FOREIGN KEY (node_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE,
                    CONSTRAINT votes_user_fk FOREIGN KEY (user_id)
                        REFERENCES users (id) ON DELETE CASCADE,
                    CONSTRAINT votes_value_check CHECK (value IN (-1, 1))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP TABLE IF EXISTS votes',
            'ALTER TABLE content_nodes DROP FOREIGN KEY content_nodes_accepted_answer_fk',
            'ALTER TABLE content_nodes DROP COLUMN accepted_answer_id',
            'ALTER TABLE content_nodes DROP COLUMN score',
        ]);
    }
}
