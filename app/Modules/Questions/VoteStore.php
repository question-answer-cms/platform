<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * Votes, scores and the accepted answer.
 *
 * `upsertVote` returns the **delta** the score must change by, computed inside the store's transaction
 * so a duplicate vote is a no-op rather than a double count. The uniqueness itself is the database's
 * `(node_id, user_id)` key, which is the only place a concurrent pair can be resolved without a race.
 */
interface VoteStore
{
    /**
     * Record a vote and return the score delta to apply.
     *
     * A first vote returns the vote value; changing a vote returns the difference; repeating the same
     * vote returns 0.
     */
    public function upsertVote(string $nodeId, string $userId, int $value): int;

    public function adjustScore(string $nodeId, int $delta): void;

    public function score(string $nodeId): int;

    public function voteOf(string $nodeId, string $userId): ?int;

    /**
     * @return array{authorId: string, acceptedAnswerId: string|null}|null
     */
    public function nodeAuthority(string $nodeId): ?array;

    public function acceptAnswer(string $questionId, ?string $answerId): void;

    public function acceptedAnswer(string $questionId): ?string;

    /**
     * Whether the node is an answer whose parent is the question.
     */
    public function answerBelongsTo(string $answerId, string $questionId): bool;
}
