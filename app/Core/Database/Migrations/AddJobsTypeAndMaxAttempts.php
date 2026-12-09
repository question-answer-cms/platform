<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Adds the job type and retry ceiling the `Job` contract requires.
 *
 * The `jobs` table as first released had `queue` and `payload` but nowhere to store the job's
 * type or its `maxAttempts`, so the contract could not be persisted. `q` is not the type —
 * several job types share the `artifacts` queue — so the column is added rather than inferred
 * from the payload, which would make every query over job types a JSON extraction and break the
 * portability rule.
 *
 * `type` is created with a default so the ALTER is valid on a table that already holds rows, and
 * the default is kept afterwards because both supported engines treat a NOT NULL column without
 * one as an error on some later ALTERs.
 */
final class AddJobsTypeAndMaxAttempts extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0014';
    }

    public function description(): string
    {
        return 'Add the type and max_attempts columns to jobs';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE jobs '
            . "ADD COLUMN type VARCHAR(64) NOT NULL DEFAULT '' COLLATE utf8mb4_bin AFTER queue, "
            . 'ADD COLUMN max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5 AFTER attempts, '
            . 'ADD COLUMN reserved_token VARBINARY(32) NULL AFTER reserved_at',
            'ALTER TABLE jobs ADD KEY jobs_type (type)',
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'ALTER TABLE jobs DROP KEY jobs_type',
            'ALTER TABLE jobs DROP COLUMN reserved_token, DROP COLUMN max_attempts, DROP COLUMN type',
        ]);
    }
}
