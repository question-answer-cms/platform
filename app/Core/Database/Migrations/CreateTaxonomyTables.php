<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Topics, collections and their membership (QA-008).
 *
 * Slugs are unique **per locale**, the same rule questions follow: the German and English pages of a
 * topic are different URLs, and a global key would force one of them to carry a suffix. Membership
 * tables carry their own timestamps so "when was this asked about" survives a question edit.
 */
final class CreateTaxonomyTables extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0022';
    }

    public function description(): string
    {
        return 'Create topic and collection tables';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            <<<'SQL'
                CREATE TABLE topics (
                    id BIGINT UNSIGNED NOT NULL,
                    locale VARCHAR(35) NOT NULL COLLATE utf8mb4_bin,
                    slug VARCHAR(120) NOT NULL COLLATE utf8mb4_bin,
                    name VARCHAR(160) NOT NULL,
                    description TEXT NULL,
                    created_at DATETIME(6) NOT NULL,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY topics_locale_slug (locale, slug)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE question_topics (
                    topic_id BIGINT UNSIGNED NOT NULL,
                    question_id BIGINT UNSIGNED NOT NULL,
                    created_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (topic_id, question_id),
                    KEY question_topics_question (question_id),
                    KEY question_topics_listing (topic_id, question_id),
                    CONSTRAINT question_topics_topic_fk FOREIGN KEY (topic_id)
                        REFERENCES topics (id) ON DELETE CASCADE,
                    CONSTRAINT question_topics_question_fk FOREIGN KEY (question_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE collections (
                    id BIGINT UNSIGNED NOT NULL,
                    locale VARCHAR(35) NOT NULL COLLATE utf8mb4_bin,
                    slug VARCHAR(120) NOT NULL COLLATE utf8mb4_bin,
                    title VARCHAR(160) NOT NULL,
                    description TEXT NULL,
                    curated TINYINT(1) NOT NULL DEFAULT 1,
                    created_at DATETIME(6) NOT NULL,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY collections_locale_slug (locale, slug)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE collection_questions (
                    collection_id BIGINT UNSIGNED NOT NULL,
                    question_id BIGINT UNSIGNED NOT NULL,
                    position INT UNSIGNED NOT NULL DEFAULT 0,
                    created_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (collection_id, question_id),
                    KEY collection_questions_order (collection_id, position, question_id),
                    CONSTRAINT collection_questions_collection_fk FOREIGN KEY (collection_id)
                        REFERENCES collections (id) ON DELETE CASCADE,
                    CONSTRAINT collection_questions_question_fk FOREIGN KEY (question_id)
                        REFERENCES content_nodes (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP TABLE IF EXISTS collection_questions',
            'DROP TABLE IF EXISTS collections',
            'DROP TABLE IF EXISTS question_topics',
            'DROP TABLE IF EXISTS topics',
        ]);
    }
}
