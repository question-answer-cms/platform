<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Voting and accepting an answer.
 *
 * Two rules that matter more than the arithmetic:
 *
 * 1. **You cannot vote for your own content.** A self-vote is a reputation loop, and allowing it makes
 *    every score on the site a measure of who votes for themselves most often.
 * 2. **Accepting is the asker's decision, and there is exactly one.** Accepting a second answer moves
 *    the mark rather than adding one, because a question with two accepted answers has no answer.
 *
 * The score change and the vote row move in one transaction; the vote's uniqueness is the database's
 * key, so a concurrent duplicate loses rather than counting twice.
 */
final class VoteService
{
    public function __construct(
        private readonly VoteStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @param int $value 1 for an upvote, -1 for a downvote.
     *
     * @throws QuestionRejected
     */
    public function vote(Actor $actor, string $nodeId, int $value): int
    {
        $this->authorizer->authorize($actor, 'vote.cast', 'content');

        if ($value !== 1 && $value !== -1) {
            throw QuestionRejected::because('a vote must be +1 or -1');
        }

        $userId = $actor->userId;

        if ($userId === null) {
            throw QuestionRejected::because('an anonymous actor cannot vote');
        }

        $authority = $this->store->nodeAuthority($nodeId);

        if ($authority === null) {
            throw QuestionRejected::because('the content does not exist');
        }

        if ($authority['authorId'] === $userId) {
            throw QuestionRejected::because('you cannot vote for your own content');
        }

        return $this->transactions->run(function () use ($nodeId, $userId, $value): int {
            $delta = $this->store->upsertVote($nodeId, $userId, $value);
            $this->store->adjustScore($nodeId, $delta);

            if ($delta !== 0) {
                $this->bus->publish(new ResourceChange('content', $nodeId, [], ['score']));
            }

            return $this->store->score($nodeId);
        });
    }

    public function score(string $nodeId): int
    {
        return $this->store->score($nodeId);
    }

    /**
     * @throws QuestionRejected
     */
    public function accept(Actor $actor, string $questionId, string $answerId): void
    {
        $this->authorizer->authorize($actor, 'answer.accept', 'content');

        $authority = $this->store->nodeAuthority($questionId);

        if ($authority === null) {
            throw QuestionRejected::because('the question does not exist');
        }

        if ($actor->userId === null || $authority['authorId'] !== $actor->userId) {
            throw QuestionRejected::because('only the person who asked can accept an answer');
        }

        if (!$this->store->answerBelongsTo($answerId, $questionId)) {
            throw QuestionRejected::because('that answer does not belong to this question');
        }

        $this->transactions->run(function () use ($questionId, $answerId): void {
            // Replacing is a single update: the mark moves, it does not accumulate.
            $this->store->acceptAnswer($questionId, $answerId);
        });

        $this->bus->publish(new ResourceChange('question', $questionId, [], ['accepted_answer']));
    }

    /**
     * @throws QuestionRejected
     */
    public function unaccept(Actor $actor, string $questionId): void
    {
        $this->authorizer->authorize($actor, 'answer.accept', 'content');

        $authority = $this->store->nodeAuthority($questionId);

        if ($authority === null) {
            throw QuestionRejected::because('the question does not exist');
        }

        if ($actor->userId === null || $authority['authorId'] !== $actor->userId) {
            throw QuestionRejected::because('only the person who asked can unaccept an answer');
        }

        if ($authority['acceptedAnswerId'] === null) {
            throw QuestionRejected::because('the question has no accepted answer');
        }

        $this->transactions->run(function () use ($questionId): void {
            $this->store->acceptAnswer($questionId, null);
        });

        $this->bus->publish(new ResourceChange('question', $questionId, [], ['accepted_answer']));
    }

    public function acceptedAnswer(string $questionId): ?string
    {
        return $this->store->acceptedAnswer($questionId);
    }
}
