<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Marking a question as a duplicate, and the 301 redirect it implies.
 *
 * Three rules:
 *
 * 1. **A duplicate points at an original, not at another duplicate.** Following a chain is resolved
 *    to the final question, and a chain that loops back is refused — a redirect loop is a live page
 *    that never loads.
 * 2. **The redirect target must be publicly visible.** If the original is moderated, private or
 *    deleted, there is no redirect: sending a reader to the original would confirm a hidden page
 *    exists, which is the leak the visibility setting prevents.
 * 3. **Only a moderator may mark a duplicate** (`question.duplicate`), because the redirect changes
 *    where readers land and hides a question from its own URL.
 */
final class DuplicateService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
    ) {
    }

    /**
     * @throws QuestionRejected
     */
    public function markDuplicate(Actor $actor, string $questionId, string $originalId): void
    {
        $this->authorizer->authorize($actor, 'question.duplicate', 'content');

        if ($questionId === $originalId) {
            throw QuestionRejected::because('a question cannot be a duplicate of itself');
        }

        $this->requireQuestion($questionId);
        $this->requireQuestion($originalId);

        if (!$this->isPubliclyVisible($originalId)) {
            throw QuestionRejected::because('the original question is not publicly visible');
        }

        if ($this->wouldCycle($questionId, $originalId)) {
            throw QuestionRejected::because('a duplicate chain cannot loop');
        }

        $this->transactions->run(function () use ($questionId, $originalId): void {
            $this->connection->execute(
                'UPDATE content_nodes SET duplicate_of_id = ?, updated_at = ? WHERE id = ?',
                [$originalId, $this->now(), $questionId]
            );
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function clearDuplicate(Actor $actor, string $questionId): void
    {
        $this->authorizer->authorize($actor, 'question.duplicate', 'content');

        $this->requireQuestion($questionId);

        $this->transactions->run(function () use ($questionId): void {
            $this->connection->execute(
                'UPDATE content_nodes SET duplicate_of_id = NULL, updated_at = ? WHERE id = ?',
                [$this->now(), $questionId]
            );
        });
    }

    /**
     * The 301 decision: null when the question is not a duplicate or the original is not public.
     *
     * @return array{status: int, targetId: string}|null
     */
    public function redirectFor(string $questionId): ?array
    {
        $row = $this->connection->fetchOne('SELECT duplicate_of_id FROM content_nodes WHERE id = ?', [$questionId]);

        if ($row === null || $row['duplicate_of_id'] === null) {
            return null;
        }

        $targetId = (string) $row['duplicate_of_id'];
        $seen = [$questionId => true];
        $hops = 0;

        while ($hops < 10) {
            // Never redirect to a hidden node: that confirms its existence.
            if (!$this->isPubliclyVisible($targetId)) {
                return null;
            }

            $next = $this->connection->fetchOne('SELECT duplicate_of_id FROM content_nodes WHERE id = ?', [$targetId]);

            if ($next === null || $next['duplicate_of_id'] === null) {
                return ['status' => 301, 'targetId' => $targetId];
            }

            $nextId = (string) $next['duplicate_of_id'];

            if (isset($seen[$nextId])) {
                return null;
            }

            $seen[$nextId] = true;
            $targetId = $nextId;
            $hops++;
        }

        return null;
    }

    private function requireQuestion(string $id): void
    {
        $row = $this->connection->fetchOne('SELECT type, deleted_at FROM content_nodes WHERE id = ?', [$id]);

        if ($row === null || (string) $row['type'] !== 'question' || $row['deleted_at'] !== null) {
            throw QuestionRejected::because('the node is not a live question');
        }
    }

    private function isPubliclyVisible(string $id): bool
    {
        $row = $this->connection->fetchOne(
            "SELECT COUNT(*) AS matches FROM content_nodes WHERE id = ? AND type = 'question' AND status = 'published' AND visibility = 'public' AND deleted_at IS NULL",
            [$id]
        );

        return (int) ($row['matches'] ?? 0) > 0;
    }

    private function wouldCycle(string $questionId, string $originalId): bool
    {
        $currentId = $originalId;
        $seen = [$questionId => true];

        for ($hop = 0; $hop < 10; $hop++) {
            if (isset($seen[$currentId])) {
                return true;
            }

            $seen[$currentId] = true;

            $row = $this->connection->fetchOne('SELECT duplicate_of_id FROM content_nodes WHERE id = ?', [$currentId]);

            if ($row === null || $row['duplicate_of_id'] === null) {
                return false;
            }

            $currentId = (string) $row['duplicate_of_id'];
        }

        return true;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
