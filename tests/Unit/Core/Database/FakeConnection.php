<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * A Connection double that records calls and returns canned rows.
 */
final class FakeConnection implements Connection
{
    /**
     * @var list<array{sql: string, params: array<int|string, scalar|null>}>
     */
    public array $calls = [];

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(
        private readonly array $rows = [],
        private readonly int $affected = 1,
        private readonly string $insertId = '42',
    ) {
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->calls[] = ['sql' => $sql, 'params' => $params];

        return $this->rows;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $this->calls[] = ['sql' => $sql, 'params' => $params];

        return $this->rows[0] ?? null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->calls[] = ['sql' => $sql, 'params' => $params];

        return $this->affected;
    }

    public function lastInsertId(): string
    {
        return $this->insertId;
    }
}
