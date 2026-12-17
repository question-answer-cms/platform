<?php

declare(strict_types=1);

namespace QuestionAnswer\Extensions\SampleBadges;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;

/**
 * Reversible sample migration creating the extension-owned badge award table.
 */
final class CreateSampleBadgesTable implements Migration
{
    public function version(): string
    {
        return '2026_12_17_0001_create_sample_badges';
    }

    public function description(): string
    {
        return 'Create ext_sample_badges table for sample badges extension';
    }

    public function isReversible(): bool
    {
        return true;
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ext_sample_badges ('
            . 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
            . 'user_id VARCHAR(64) NOT NULL, '
            . 'badge_slug VARCHAR(64) NOT NULL, '
            . 'awarded_at DATETIME NOT NULL'
            . ')'
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS ext_sample_badges');
    }
}
