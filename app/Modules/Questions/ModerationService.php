<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Hiding, restoring and locking content, with a recorded reason.
 *
 * Two things this class exists to make impossible:
 *
 * 1. **A moderation action without a reason.** "Hidden" with no explanation is unauditable and
 *    unappealable, so every hide and lock requires one and it is stored on the node.
 * 2. **A stale public cache after a hide.** The `ResourceChange` is published with
 *    `becameNonPublic`, so the projection invalidator drops the public visibility tag synchronously —
 *    a hidden question does not linger in a warm page for the length of a TTL.
 *
 * Locking is separate from status: a locked question stays published and readable but refuses further
 * edits, which is what "locked" means to a reader.
 */
final class ModerationService
{
    public const VERIFIED = 'verified';

    public const UNVERIFIED = 'unverified';

    public function __construct(
        private readonly ContentNodeService $nodes,
        private readonly ContentNodeStore $nodeStore,
        private readonly ModerationStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @throws QuestionRejected
     */
    public function hide(Actor $actor, string $nodeId, string $reason): ContentNode
    {
        $this->authorizer->authorize($actor, 'moderation.hide', 'content');

        $this->requireReason($reason);
        $node = $this->requireNode($nodeId);

        if ($node->status !== 'published') {
            throw QuestionRejected::because('only published content can be hidden');
        }

        return $this->transactions->run(function () use ($nodeId, $reason): ContentNode {
            $hidden = $this->nodes->transitionStatus($nodeId, 'moderated');
            $this->store->saveReason($nodeId, trim($reason));
            $this->announce($hidden, ['status', 'visibility'], true);

            return $hidden;
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function restore(Actor $actor, string $nodeId, string $reason): ContentNode
    {
        $this->authorizer->authorize($actor, 'moderation.restore', 'content');

        $this->requireReason($reason);
        $node = $this->requireNode($nodeId);

        if ($node->status !== 'moderated') {
            throw QuestionRejected::because('only hidden content can be restored');
        }

        return $this->transactions->run(function () use ($nodeId, $reason): ContentNode {
            $restored = $this->nodes->transitionStatus($nodeId, 'published');
            // The new reason explains the restore; the old one is in the audit trail.
            $this->store->saveReason($nodeId, trim($reason));
            $this->announce($restored, ['status', 'visibility'], false);

            return $restored;
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function lock(Actor $actor, string $nodeId, string $reason): void
    {
        $this->authorizer->authorize($actor, 'moderation.lock', 'content');

        $this->requireReason($reason);
        $node = $this->requireNode($nodeId);

        $this->transactions->run(function () use ($nodeId, $reason): void {
            $this->store->setLocked($nodeId, true);
            $this->store->saveReason($nodeId, trim($reason));
        });

        $this->announce($node, ['locked'], false);
    }

    /**
     * @throws QuestionRejected
     */
    public function unlock(Actor $actor, string $nodeId): void
    {
        $this->authorizer->authorize($actor, 'moderation.lock', 'content');

        $node = $this->requireNode($nodeId);

        $this->transactions->run(function () use ($nodeId): void {
            $this->store->setLocked($nodeId, false);
            $this->store->saveReason($nodeId, null);
        });

        $this->announce($node, ['locked'], false);
    }

    /**
     * @throws QuestionRejected
     */
    public function verify(Actor $actor, string $nodeId): void
    {
        $this->authorizer->authorize($actor, 'content.verify', 'content');

        $this->requireNode($nodeId);

        $this->transactions->run(function () use ($nodeId): void {
            $this->store->setVerification($nodeId, self::VERIFIED);
        });
    }

    /**
     * The editorial gate: an unverified node may be drafted and edited but not published.
     *
     * @throws QuestionRejected
     */
    public function assertVerified(string $nodeId): void
    {
        $metadata = $this->store->metadata($nodeId);

        if ($metadata === null || $metadata['verification'] !== self::VERIFIED) {
            throw QuestionRejected::because('the content has not been editorially verified');
        }
    }

    public function isLocked(string $nodeId): bool
    {
        $metadata = $this->store->metadata($nodeId);

        return $metadata !== null && $metadata['lockedAt'] !== null;
    }

    /**
     * @throws QuestionRejected
     */
    private function requireNode(string $nodeId): ContentNode
    {
        $node = $this->nodeStore->find($nodeId);

        if ($node === null) {
            throw QuestionRejected::because('the content does not exist');
        }

        return $node;
    }

    /**
     * @throws QuestionRejected
     */
    private function requireReason(string $reason): void
    {
        $trimmed = trim($reason);

        if ($trimmed === '') {
            throw QuestionRejected::because('a moderation action needs a reason');
        }

        if (mb_strlen($trimmed) > 500) {
            throw QuestionRejected::because('the reason is longer than 500 characters');
        }
    }

    /**
     * @param list<string> $changedFields
     */
    private function announce(ContentNode $node, array $changedFields, bool $becameNonPublic): void
    {
        $this->bus->publish(new ResourceChange(
            resourceType: $node->type->value,
            resourceId: $node->id,
            locales: [$node->locale],
            changedFields: $changedFields,
            becameNonPublic: $becameNonPublic,
        ));
    }
}
