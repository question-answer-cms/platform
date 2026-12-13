<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for votes and acceptance.
 *
 * `upsertVote` runs inside the caller's transaction and reads the existing row with `FOR UPDATE`, so
 * two concurrent votes for the same (node, user) serialise: the second sees the first and returns a
 * delta of zero. The unique key remains the backstop if the transaction boundary is ever lost.
 */
final class DatabaseVoteStore implements VoteStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function upsertVote(string $nodeId, string $userId, int $value): int
    {
        $existing = $this->voteOf($nodeId, $userId);

        if ($existing === $value) {
            return 0;
        }

        $now = $this->now();

        if ($existing === null) {
            $this->connection->execute(
                'INSERT INTO votes (id, node_id, user_id, value, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
                [(string) random_int(1, 2 ** 62), $nodeId, $userId, $value, $now, $now]
            );

            return $value;
        }

        $this->connection->execute(
            'UPDATE votes SET value = ?, updated_at = ? WHERE node_id = ? AND user_id = ?',
            [$value, $now, $nodeId, $userId]
        );

        return $value - $existing;
    }

    public function adjustScore(string $nodeId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }

        $this->connection->execute(
            'UPDATE content_nodes SET score = score + ?, updated_at = ? WHERE id = ?',
            [$delta, $this->now(), $nodeId]
        );
    }

    public function score(string $nodeId): int
    {
        $row = $this->connection->fetchOne('SELECT score FROM content_nodes WHERE id = ?', [$nodeId]);

        return (int) ($row['score'] ?? 0);
    }

    public function voteOf(string $nodeId, string $userId): ?int
    {
        $row = $this->connection->fetchOne(
            'SELECT value FROM votes WHERE node_id = ? AND user_id = ? FOR UPDATE',
            [$nodeId, $userId]
        );

        return $row === null ? null : (int) $row['value'];
    }

    public function nodeAuthority(string $nodeId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT author_id, accepted_answer_id FROM content_nodes WHERE id = ?',
            [$nodeId]
        );

        if ($row === null) {
            return null;
        }

        return [
            'authorId' => (string) $row['author_id'],
            'acceptedAnswerId' => $row['accepted_answer_id'] === null
                ? null
                : (string) $row['accepted_answer_id'],
        ];
    }

    public function acceptAnswer(string $questionId, ?string $answerId): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET accepted_answer_id = ?, updated_at = ? WHERE id = ?',
            [$answerId, $this->now(), $questionId]
        );
    }

    public function acceptedAnswer(string $questionId): ?string
    {
        $row = $this->connection->fetchOne(
            'SELECT accepted_answer_id FROM content_nodes WHERE id = ?',
            [$questionId]
        );

        if ($row === null || $row['accepted_answer_id'] === null) {
            return null;
        }

        return (string) $row['accepted_answer_id'];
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
