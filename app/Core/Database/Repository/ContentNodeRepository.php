<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Repository;

/**
 * Write model for `content_nodes`.
 *
 * The methods are deliberately narrow: create a node, move its status, change its visibility,
 * soft-delete it, read it back. Every one is a single statement plus, where it matters, the
 * timestamp the schema expects. Nothing here builds SQL from its arguments.
 */
final class ContentNodeRepository extends WriteRepository
{
    /**
     * Insert one node.
     *
     * @param array{
     *     id: int,
     *     type: string,
     *     parent_id: int|null,
     *     root_id: int,
     *     depth: int,
     *     author_id: int,
     *     status: string,
     *     visibility: string,
     *     locale: string,
     *     body_text: string,
     *     translation_group_id?: string|null,
     *     current_revision_id?: int|null,
     *     published_at?: string|null,
     *     created_at?: string,
     *     updated_at?: string,
     *     deleted_at?: string|null,
     * } $node
     */
    public function insert(array $node): void
    {
        $now = $this->now();

        $this->connection->execute(
            'INSERT INTO content_nodes ('
            . 'id, type, parent_id, root_id, depth, author_id, status, visibility, locale, '
            . 'translation_group_id, current_revision_id, body_text, published_at, created_at, updated_at, deleted_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $node['id'],
                $node['type'],
                $node['parent_id'],
                $node['root_id'],
                $node['depth'],
                $node['author_id'],
                $node['status'],
                $node['visibility'],
                $node['locale'],
                $node['translation_group_id'] ?? null,
                $node['current_revision_id'] ?? null,
                $node['body_text'],
                $node['published_at'] ?? null,
                $node['created_at'] ?? $now,
                $node['updated_at'] ?? $now,
                $node['deleted_at'] ?? null,
            ]
        );
    }

    /**
     * Insert many nodes in one transaction.
     *
     * Rows are normalised first, so a fixture that forgot a column fails with a clear message
     * instead of a driver error naming a column the caller never wrote.
     *
     * @param iterable<array<string, mixed>> $nodes
     */
    public function insertMany(iterable $nodes): int
    {
        $count = 0;

        $this->transaction(function () use ($nodes, &$count): void {
            foreach ($nodes as $node) {
                $this->insert($this->normalise($node));
                $count++;
            }
        });

        return $count;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{
     *     id: int,
     *     type: string,
     *     parent_id: int|null,
     *     root_id: int,
     *     depth: int,
     *     author_id: int,
     *     status: string,
     *     visibility: string,
     *     locale: string,
     *     body_text: string,
     *     translation_group_id: string|null,
     *     current_revision_id: int|null,
     *     published_at: string|null,
     *     created_at: string,
     *     updated_at: string,
     *     deleted_at: string|null,
     * }
     */
    private function normalise(array $row): array
    {
        $required = ['id', 'type', 'root_id', 'depth', 'author_id', 'status', 'visibility', 'locale', 'body_text'];

        foreach ($required as $key) {
            if (!array_key_exists($key, $row)) {
                throw new \InvalidArgumentException(sprintf('A content node row must define "%s".', $key));
            }
        }

        $now = $this->now();

        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'parent_id' => isset($row['parent_id']) ? (int) $row['parent_id'] : null,
            'root_id' => (int) $row['root_id'],
            'depth' => (int) $row['depth'],
            'author_id' => (int) $row['author_id'],
            'status' => (string) $row['status'],
            'visibility' => (string) $row['visibility'],
            'locale' => (string) $row['locale'],
            'body_text' => (string) $row['body_text'],
            'translation_group_id' => isset($row['translation_group_id']) ? (string) $row['translation_group_id'] : null,
            'current_revision_id' => isset($row['current_revision_id']) ? (int) $row['current_revision_id'] : null,
            'published_at' => isset($row['published_at']) ? (string) $row['published_at'] : null,
            'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : $now,
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : $now,
            'deleted_at' => isset($row['deleted_at']) ? (string) $row['deleted_at'] : null,
        ];
    }

    public function publish(int $id): void
    {
        $now = $this->now();

        $this->connection->execute(
            'UPDATE content_nodes SET status = ?, published_at = ?, updated_at = ? WHERE id = ?',
            ['published', $now, $now, $id]
        );
    }

    public function setVisibility(int $id, string $visibility): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET visibility = ?, updated_at = ? WHERE id = ?',
            [$visibility, $this->now(), $id]
        );
    }

    /**
     * Soft delete. The row stays because a thread's structure and audit trail depend on it.
     */
    public function softDelete(int $id): void
    {
        $now = $this->now();

        $this->connection->execute(
            'UPDATE content_nodes SET status = ?, deleted_at = ?, updated_at = ? WHERE id = ?',
            ['deleted', $now, $now, $id]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->connection->fetchOne('SELECT * FROM content_nodes WHERE id = ?', [$id]);
    }

    /**
     * The thread a node belongs to, ordered by depth then id — the shape the
     * `UNIQUE (root_id, depth, id)` index was designed for.
     *
     * @return list<array<string, mixed>>
     */
    public function thread(int $rootId): array
    {
        return $this->connection->fetchAll(
            'SELECT * FROM content_nodes WHERE root_id = ? ORDER BY depth, id',
            [$rootId]
        );
    }

    public function count(): int
    {
        $row = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM content_nodes');

        return is_array($row) ? (int) ($row['total'] ?? 0) : 0;
    }
}
