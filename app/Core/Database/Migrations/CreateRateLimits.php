<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Rate-limit windows for SEC-005.
 *
 * One row per limiter key, not one per attempt: the limiter is a fixed window, so a counter and the
 * window's start are all the state there is. A sliding log would need a row per request and a
 * delete on every hit, which is a different (and much more expensive) design.
 *
 * `limiter_key` holds a SHA-256 of the real key, so a key can be an email address or an IP address
 * without the column width depending on it and without those values appearing in plaintext.
 */
final class CreateRateLimits extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0015';
    }

    public function description(): string
    {
        return 'Create the rate_limits table';
    }

    public function up(Connection $connection): void
    {
        $this->statement($connection, <<<'SQL'
            CREATE TABLE rate_limits (
                limiter_key CHAR(64) NOT NULL,
                window_start BIGINT UNSIGNED NOT NULL,
                attempts INT UNSIGNED NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (limiter_key),
                KEY rate_limits_updated_at (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(Connection $connection): void
    {
        $this->statement($connection, 'DROP TABLE IF EXISTS rate_limits');
    }
}
