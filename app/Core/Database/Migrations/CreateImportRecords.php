<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The external-ID to local-ID map for content import (QA-012).
 *
 * Idempotency by external ID is a table rather than a heuristic: re-importing the same file must
 * recognise what it already wrote even if a slug or title changed locally, and the identity that
 * survives edits is the external one.
 */
final class CreateImportRecords extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0027';
    }

    public function description(): string
    {
        return 'Create the import records map';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE import_records (
                external_id VARCHAR(191) NOT NULL COLLATE utf8mb4_bin,
                kind VARCHAR(16) NOT NULL COLLATE utf8mb4_bin,
                local_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (external_id),
                KEY import_records_local (kind, local_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS import_records');
    }
}
