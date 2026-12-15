<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Duplicate-of pointer and the full-text index used for related questions (QA-009).
 *
 * `duplicate_of_id` is a self-reference with `ON DELETE SET NULL`: deleting the original removes the
 * redirect rather than leaving a dangling one - and deleting a duplicate removes only the duplicate.
 *
 * The full-text index is on `(title, body_text)` so the similarity part of "related" is one indexed
 * query rather than a `LIKE` scan.
 */
final class AddDuplicateAndFulltext extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0028';
    }

    public function description(): string
    {
        return 'Add duplicate questions and the full-text index';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes ADD COLUMN duplicate_of_id BIGINT UNSIGNED NULL AFTER canonical_answer_id',
            'ALTER TABLE content_nodes ADD CONSTRAINT content_nodes_duplicate_of_fk '
            . 'FOREIGN KEY (duplicate_of_id) REFERENCES content_nodes (id) ON DELETE SET NULL',
            'CREATE FULLTEXT INDEX content_nodes_fulltext ON content_nodes (title, body_text)',
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP INDEX content_nodes_fulltext ON content_nodes',
            'ALTER TABLE content_nodes DROP FOREIGN KEY content_nodes_duplicate_of_fk',
            'ALTER TABLE content_nodes DROP COLUMN duplicate_of_id',
        ]);
    }
}
