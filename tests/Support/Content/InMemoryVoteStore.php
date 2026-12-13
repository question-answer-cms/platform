<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Modules\Questions\VoteStore;

/**
 * In-memory votes with the SQL store's delta semantics.
 */
final class InMemoryVoteStore implements VoteStore
{
    /**
     * @var array<string, array<string, int>>
     */
    private array $votes = [];

    /**
     * @var array<string, int>
     */
    private array $scores = [];

    /**
     * @var array<string, array{authorId: string, acceptedAnswerId: string|null}>
     */
    private array $nodes = [];

    /**
     * @var array<string, string>
     */
    private array $answerParents = [];

    public function node(string $nodeId, string $authorId, ?string $acceptedAnswerId = null): void
    {
        $this->nodes[$nodeId] = ['authorId' => $authorId, 'acceptedAnswerId' => $acceptedAnswerId];
    }

    public function answer(string $answerId, string $questionId, string $authorId): void
    {
        $this->answerParents[$answerId] = $questionId;
        $this->node($answerId, $authorId);
    }

    public function upsertVote(string $nodeId, string $userId, int $value): int
    {
        $existing = $this->votes[$nodeId][$userId] ?? null;

        if ($existing === $value) {
            return 0;
        }

        $this->votes[$nodeId][$userId] = $value;

        return $existing === null ? $value : $value - $existing;
    }

    public function adjustScore(string $nodeId, int $delta): void
    {
        $this->scores[$nodeId] = ($this->scores[$nodeId] ?? 0) + $delta;
    }

    public function score(string $nodeId): int
    {
        return $this->scores[$nodeId] ?? 0;
    }

    public function voteOf(string $nodeId, string $userId): ?int
    {
        return $this->votes[$nodeId][$userId] ?? null;
    }

    public function nodeAuthority(string $nodeId): ?array
    {
        return $this->nodes[$nodeId] ?? null;
    }

    public function acceptAnswer(string $questionId, ?string $answerId): void
    {
        if (isset($this->nodes[$questionId])) {
            $this->nodes[$questionId]['acceptedAnswerId'] = $answerId;
        }
    }

    public function acceptedAnswer(string $questionId): ?string
    {
        return $this->nodes[$questionId]['acceptedAnswerId'] ?? null;
    }

    public function answerBelongsTo(string $answerId, string $questionId): bool
    {
        return ($this->answerParents[$answerId] ?? null) === $questionId;
    }
}
