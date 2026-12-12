<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Title and slug for content nodes (QA-002).
 *
 * A question needs a human title and a URL slug; neither existed on `content_nodes`, which carried
 * only the denormalised body. The slug is unique **per locale**, because two locales legitimately
 * have different words for the same question and a single global key would force artificial suffixes.
 *
 * Nullable with a nullable unique key: a node that is not a question (an answer, a comment) has no
 * slug, and MySQL permits many NULLs in a unique index — which is exactly the behaviour wanted.
 */
final class AddQuestionTitleAndSlug extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0020';
    }

    public function description(): string
    {
        return 'Add title and slug to content nodes';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes ADD COLUMN title VARCHAR(255) NULL AFTER locale',
            'ALTER TABLE content_nodes ADD COLUMN slug VARCHAR(200) NULL AFTER title',
            'ALTER TABLE content_nodes ADD UNIQUE KEY content_nodes_locale_slug (locale, slug)',
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes DROP INDEX content_nodes_locale_slug',
            'ALTER TABLE content_nodes DROP COLUMN slug',
            'ALTER TABLE content_nodes DROP COLUMN title',
        ]);
    }
}
