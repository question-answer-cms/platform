<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Admits the `reply` content type (SEC-…/QA-001).
 *
 * The released `content_nodes` table constrains `type` to question, answer, clarification and
 * comment, but the content model calls for replies — a response to a comment, one level below a
 * comment in the thread. Without this, the fifth type cannot be stored at all, and the alternative
 * (promoting a reply to a comment) would lose the distinction the rules table is built on.
 *
 * `depth <= 6` already covers the deepest type, so no depth change is needed.
 */
final class AddReplyContentNodeType extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0017';
    }

    public function description(): string
    {
        return 'Allow the reply content node type';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes DROP CONSTRAINT content_nodes_type_check',
            "ALTER TABLE content_nodes ADD CONSTRAINT content_nodes_type_check "
            . "CHECK (type IN ('question', 'answer', 'clarification', 'comment', 'reply'))",
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes DROP CONSTRAINT content_nodes_type_check',
            "ALTER TABLE content_nodes ADD CONSTRAINT content_nodes_type_check "
            . "CHECK (type IN ('question', 'answer', 'clarification', 'comment'))",
        ]);
    }
}
