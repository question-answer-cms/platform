<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Revision history and restoring an older revision.
 *
 * Every edit already stores a revision (author and time), so this class is the read side plus the one
 * write that is not an edit: **restoring** an old revision. A restore does not rewrite history — it
 * records a new revision with the old content, because the fact that someone rolled back is itself part
 * of the history.
 */
final class RevisionHistory
{
    public function __construct(
        private readonly ContentNodeStore $nodeStore,
        private readonly QuestionStore $revisions,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     *
     * @throws QuestionRejected
     */
    public function latest(string $nodeId): ?array
    {
        return $this->revisions->latestRevision($nodeId);
    }

    /**
     * Restore an old revision's content as a new revision.
     *
     * @throws QuestionRejected
     */
    public function restore(Actor $actor, string $nodeId, string $revisionId): void
    {
        $this->authorizer->authorize($actor, 'revision.restore', 'content');

        $node = $this->nodeStore->find($nodeId);

        if ($node === null) {
            throw QuestionRejected::because('the content does not exist');
        }

        $revision = $this->revisions->revision($nodeId, $revisionId);

        if ($revision === null) {
            throw QuestionRejected::because('the revision does not belong to this content');
        }

        $blocks = [];

        foreach ($revision['blocks'] as $block) {
            $blocks[] = new ContentBlock($block['type'], $block['data']);
        }

        if ($blocks === []) {
            throw QuestionRejected::because('the revision has no content to restore');
        }

        $this->transactions->run(function () use ($actor, $node, $blocks): void {
            $this->revisions->addRevision($node->id, $blocks, $actor->userId ?? '');
        });

        $this->bus->publish(new ResourceChange(
            resourceType: $node->type->value,
            resourceId: $node->id,
            locales: [$node->locale],
            changedFields: ['body', 'revision'],
        ));
    }
}
