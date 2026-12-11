<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Database;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Counts every database call, so a test can assert that a path made none.
 */
final class CountingConnection implements Connection
{
    public int $calls = 0;

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->calls++;

        return [];
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $this->calls++;

        return null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->calls++;

        return 0;
    }

    public function lastInsertId(): string
    {
        $this->calls++;

        return '0';
    }
}
