<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Adds the `content_nodes.current_revision_id` foreign key.
 *
 * It is a separate migration because it points at `content_revisions`, which cannot be
 * created before `content_nodes` owns the row it belongs to. Splitting the circular reference
 * across two migrations is the portable way to express it: neither engine can create both
 * tables with both foreign keys in one statement.
 */
final class AddContentNodesCurrentRevisionForeignKey extends AbstractSchemaMigration
{
    private const CONSTRAINT = 'content_nodes_current_revision_fk';

    public function version(): string
    {
        return '0013';
    }

    public function description(): string
    {
        return 'Add the current_revision_id foreign key to content_nodes';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, sprintf(
            'ALTER TABLE content_nodes ADD CONSTRAINT %s FOREIGN KEY (current_revision_id) '
            . 'REFERENCES content_revisions (id) ON DELETE SET NULL',
            self::CONSTRAINT
        ));
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, sprintf(
            'ALTER TABLE content_nodes DROP FOREIGN KEY %s',
            self::CONSTRAINT
        ));
    }
}
