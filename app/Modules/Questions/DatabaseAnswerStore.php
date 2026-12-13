<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for answer revisions and the question's answer counter.
 */
final class DatabaseAnswerStore implements AnswerStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function addRevision(string $answerId, array $blocks, string $editorId): string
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
            [$id, $answerId, $encoded, $editorId, $this->now()]
        );

        return $id;
    }

    public function latestRevision(string $answerId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT id, body_blocks FROM content_revisions WHERE node_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$answerId]
        );

        if ($row === null) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode((string) $row['body_blocks'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $blocks = [];

        if (is_array($decoded)) {
            foreach ($decoded as $block) {
                if (is_array($block) && isset($block['type']) && is_string($block['type'])) {
                    $blocks[] = [
                        'type' => $block['type'],
                        'data' => is_array($block['data'] ?? null) ? $block['data'] : [],
                    ];
                }
            }
        }

        return ['id' => (string) $row['id'], 'blocks' => $blocks];
    }


    /**
     * Microsecond precision matters: two revisions written in the same second would otherwise tie,
     * and with random ids as the tie-break the "latest" revision could be the older one.
     */
    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
    public function incrementAnswerCount(string $questionId): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET answer_count = answer_count + 1 WHERE id = ?',
            [$questionId]
        );
    }

    public function decrementAnswerCount(string $questionId): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET answer_count = answer_count - 1 WHERE id = ? AND answer_count > 0',
            [$questionId]
        );
    }

    public function answerCount(string $questionId): int
    {
        $row = $this->connection->fetchOne('SELECT answer_count FROM content_nodes WHERE id = ?', [$questionId]);

        return (int) ($row['answer_count'] ?? 0);
    }
}
