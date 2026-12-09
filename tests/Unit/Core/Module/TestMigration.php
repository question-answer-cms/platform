<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Module;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;

/**
 * A reversible migration double, used to give the registry a real class-string.
 */
final class TestMigration implements Migration
{
    public function version(): string
    {
        return '2026_12_07_000001_create_questions';
    }

    public function description(): string
    {
        return 'Create the questions table';
    }

    public function isReversible(): bool
    {
        return true;
    }

    public function up(Connection $connection): void
    {
    }

    public function down(Connection $connection): void
    {
    }
}
