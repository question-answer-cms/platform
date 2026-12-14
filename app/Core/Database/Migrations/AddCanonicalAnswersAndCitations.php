<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * A canonical answer and citations (QA-011).
 *
 * The canonical answer is separate from the accepted answer: the asker marks what solved *their*
 * question, an editor marks what the site considers the best reference answer. Both are self-references
 * with `ON DELETE SET NULL`.
 *
 * Citations store a URL **hash** for uniqueness rather than a prefix index on the URL: a citation is
 * identified by its address, and a 2048-character string indexed by prefix collides for links that
 * share a scheme and host.
 */
final class AddCanonicalAnswersAndCitations extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0025';
    }

    public function description(): string
    {
        return 'Add canonical answer and citations';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE content_nodes ADD COLUMN canonical_answer_id BIGINT UNSIGNED NULL AFTER accepted_answer_id',
            'ALTER TABLE content_nodes ADD CONSTRAINT content_nodes_canonical_answer_fk '
            . 'FOREIGN KEY (canonical_answer_id) REFERENCES content_nodes (id) ON DELETE SET NULL',
            <<<'SQL'
                CREATE TABLE citations (
                    id BIGINT UNSIGNED NOT NULL,
                    node_id BIGINT UNSIGNED NOT NULL,
                    url VARCHAR(2048) NOT NULL,
                    url_hash BINARY(32) NOT NULL,
                    title VARCHAR(300) NOT NULL,
                    accessed_at DATE NOT NULL,
                    verified TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME(6) NOT NULL,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY citations_node_url (node_id, url_hash),
                    KEY citations_node (node_id),
                    CONSTRAINT citations_node_fk FOREIGN KEY (node_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP TABLE IF EXISTS citations',
            'ALTER TABLE content_nodes DROP FOREIGN KEY content_nodes_canonical_answer_fk',
            'ALTER TABLE content_nodes DROP COLUMN canonical_answer_id',
        ]);
    }
}
