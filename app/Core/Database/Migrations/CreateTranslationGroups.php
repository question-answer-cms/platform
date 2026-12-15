<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Translation groups and the per-locale links that detect staleness (I18N-004).
 *
 * Additive: two new tables, no change to existing ones. Reversible by dropping them.
 *
 * The group is its own row so membership is explicit even for a group that has no translations yet;
 * each link is a **per-locale record with its own revision chain** -- the source hash is recorded on
 * the link, not shared, so a translation that was made from an older source revision can be detected
 * by comparing hashes instead of a timestamp.
 */
final class CreateTranslationGroups extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0029';
    }

    public function description(): string
    {
        return 'Create translation groups and links';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            <<<'SQL'
                CREATE TABLE translation_groups (
                    id BINARY(16) NOT NULL,
                    created_at DATETIME(6) NOT NULL,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE translation_links (
                    node_id BIGINT UNSIGNED NOT NULL,
                    group_id BINARY(16) NOT NULL,
                    locale VARCHAR(16) NOT NULL,
                    source_node_id BIGINT UNSIGNED NOT NULL,
                    source_revision_id BIGINT UNSIGNED NULL,
                    source_hash BINARY(32) NULL,
                    stale TINYINT(1) NOT NULL DEFAULT 0,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (node_id),
                    UNIQUE KEY translation_links_group_locale (group_id, locale),
                    KEY translation_links_group (group_id),
                    KEY translation_links_source (source_node_id),
                    CONSTRAINT translation_links_node_fk FOREIGN KEY (node_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE,
                    CONSTRAINT translation_links_group_fk FOREIGN KEY (group_id)
                        REFERENCES translation_groups (id) ON DELETE CASCADE,
                    CONSTRAINT translation_links_source_fk FOREIGN KEY (source_node_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP TABLE IF EXISTS translation_links',
            'DROP TABLE IF EXISTS translation_groups',
        ]);
    }
}
