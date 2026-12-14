<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for citations and the canonical answer.
 */
final class DatabaseCitationStore implements CitationStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function add(string $nodeId, Citation $citation): string
    {
        $id = $citation->id;

        $this->connection->execute(
            'INSERT INTO citations (id, node_id, url, url_hash, title, accessed_at, verified, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id,
                $nodeId,
                $citation->url,
                hash('sha256', $citation->url, true),
                $citation->title,
                $citation->accessedAt,
                $citation->verified ? 1 : 0,
                $this->now(),
                $this->now(),
            ]
        );

        return $id;
    }

    public function forNode(string $nodeId): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT id, url, title, accessed_at, verified FROM citations WHERE node_id = ? ORDER BY created_at ASC, id ASC',
            [$nodeId]
        );

        $citations = [];

        foreach ($rows as $row) {
            $citations[] = new Citation(
                id: (string) $row['id'],
                url: (string) $row['url'],
                title: (string) $row['title'],
                accessedAt: (string) $row['accessed_at'],
                verified: (int) $row['verified'] === 1,
            );
        }

        return $citations;
    }

    public function markVerified(string $citationId): bool
    {
        return $this->connection->execute(
            'UPDATE citations SET verified = 1, updated_at = ? WHERE id = ?',
            [$this->now(), $citationId]
        ) > 0;
    }

    public function setCanonicalAnswer(string $questionId, ?string $answerId): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET canonical_answer_id = ?, updated_at = ? WHERE id = ?',
            [$answerId, $this->now(), $questionId]
        );
    }

    public function canonicalAnswer(string $questionId): ?string
    {
        $row = $this->connection->fetchOne(
            'SELECT canonical_answer_id FROM content_nodes WHERE id = ?',
            [$questionId]
        );

        if ($row === null || $row['canonical_answer_id'] === null) {
            return null;
        }

        return (string) $row['canonical_answer_id'];
    }

    public function answerBelongsTo(string $answerId, string $questionId): bool
    {
        $row = $this->connection->fetchOne(
            "SELECT COUNT(*) AS matches FROM content_nodes WHERE id = ? AND type = 'answer' AND parent_id = ?",
            [$answerId, $questionId]
        );

        return (int) ($row['matches'] ?? 0) > 0;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
