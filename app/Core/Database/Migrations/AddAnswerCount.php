<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The answer counter on a question (QA-003).
 *
 * A count that is incremented in the same transaction as the answer is the only version that cannot
 * disagree with the rows; a derived `COUNT(*)` on every listing would be correct but is exactly the
 * query a thread listing cannot afford.
 */
final class AddAnswerCount extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0021';
    }

    public function description(): string
    {
        return 'Add the answer counter to content nodes';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes ADD COLUMN answer_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER body_text',
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'ALTER TABLE content_nodes DROP COLUMN answer_count');
    }
}
