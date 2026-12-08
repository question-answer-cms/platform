<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The job queue behind CORE-013, mail and artifact regeneration.
 *
 * `(queue, priority, available_at)` serves the contended dequeue, and the unique
 * `(queue, dedupe_key)` is what stops a re-queued publish writing the job twice.
 */
final class CreateJobs extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0010';
    }

    public function description(): string
    {
        return 'Create the jobs table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE jobs (
                id BIGINT UNSIGNED NOT NULL,
                queue VARCHAR(32) NOT NULL COLLATE utf8mb4_bin,
                priority TINYINT UNSIGNED NOT NULL,
                payload JSON NOT NULL,
                dedupe_key VARBINARY(32) NULL,
                available_at DATETIME(6) NOT NULL,
                reserved_at DATETIME(6) NULL,
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                failed_at DATETIME(6) NULL,
                last_error VARCHAR(500) NULL,
                PRIMARY KEY (id),
                KEY jobs_dequeue (queue, priority, available_at),
                UNIQUE KEY jobs_dedupe (queue, dedupe_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS jobs');
    }
}
