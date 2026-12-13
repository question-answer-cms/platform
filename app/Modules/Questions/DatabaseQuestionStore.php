<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use JsonException;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for question title, slug and revisions.
 */
final class DatabaseQuestionStore implements QuestionStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function slugExists(string $locale, string $slug, ?string $exceptNodeId = null): bool
    {
        $sql = 'SELECT COUNT(*) AS matches FROM content_nodes WHERE locale = ? AND slug = ?';
        $parameters = [$locale, $slug];

        if ($exceptNodeId !== null) {
            $sql .= ' AND id <> ?';
            $parameters[] = $exceptNodeId;
        }

        $row = $this->connection->fetchOne($sql, $parameters);

        return (int) ($row['matches'] ?? 0) > 0;
    }

    public function saveTitleAndSlug(string $nodeId, string $title, string $slug): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET title = ?, slug = ?, updated_at = ? WHERE id = ?',
            [$title, $slug, gmdate('Y-m-d H:i:s'), $nodeId]
        );
    }

    public function addRevision(string $nodeId, array $blocks, string $editorId): string
    {
        $id = (string) random_int(1, 2 ** 62);

        $encoded = json_encode(
            array_map(
                static fn (ContentBlock $block): array => ['type' => $block->type, 'data' => $block->data],
                $blocks
            ),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );

        $this->connection->execute(
            'INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES (?, ?, ?, ?, ?)',
            [$id, $nodeId, $encoded, $editorId, $this->now()]
        );

        return $id;
    }


    /**
     * Microsecond precision matters: two revisions written in the same second would otherwise tie,
     * and with random ids as the tie-break the "latest" revision could be the older one.
     */
    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
    public function latestRevision(string $nodeId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT id, body_blocks FROM content_revisions WHERE node_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$nodeId]
        );

        return $row === null ? null : $this->decodeRevision($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    private function decodeRevision(array $row): ?array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode((string) $row['body_blocks'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        /** @var list<array{type: string, data: array<string, mixed>}> $blocks */
        $blocks = [];

        foreach ($decoded as $block) {
            if (is_array($block) && isset($block['type']) && is_string($block['type'])) {
                $blocks[] = [
                    'type' => $block['type'],
                    'data' => is_array($block['data'] ?? null) ? $block['data'] : [],
                ];
            }
        }

        return ['id' => (string) $row['id'], 'blocks' => $blocks];
    }
    public function revision(string $nodeId, string $revisionId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT id, body_blocks FROM content_revisions WHERE node_id = ? AND id = ?',
            [$nodeId, $revisionId]
        );

        if ($row === null) {
            return null;
        }

        return $this->decodeRevision($row);
    }
    public function titleAndSlug(string $nodeId): ?array
    {
        $row = $this->connection->fetchOne('SELECT title, slug FROM content_nodes WHERE id = ?', [$nodeId]);

        if ($row === null) {
            return null;
        }

        return [
            'title' => $row['title'] === null ? null : (string) $row['title'],
            'slug' => $row['slug'] === null ? null : (string) $row['slug'],
        ];
    }
}
