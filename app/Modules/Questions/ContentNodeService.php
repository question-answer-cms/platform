<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * The only way a content node is created or changed.
 *
 * Every mutating method does the same three things in the same order: **check the rules**, **write
 * inside a transaction**, **publish a `ResourceChange`**. The publish happens inside the transaction
 * so a change that is rolled back is never announced to the cache, which would otherwise invalidate
 * entries for something that did not happen — a cache miss instead of a stale page, but also wasted
 * work and confusing logs.
 *
 * Moves are restricted to leaf nodes. Re-parenting a subtree would need depth and root recomputation
 * for every descendant, and doing that half-way — moving the node and leaving its children pointing
 * at a stale root — is worse than refusing the move. `hasChildren()` makes the refusal explicit.
 */
final class ContentNodeService
{
    /**
     * @param (callable(): string)|null $idGenerator
     */
    public function __construct(
        private readonly ContentNodeStore $store,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
        private readonly ContentNodeRules $rules = new ContentNodeRules(),
        private mixed $idGenerator = null,
    ) {
    }

    /**
     * @throws ContentNodeRejected
     */
    public function create(
        ContentNodeType $type,
        ?string $parentId,
        string $authorId,
        string $locale,
        string $status = 'published',
        string $visibility = 'public',
        string $bodyText = '',
    ): ContentNode {
        if (!in_array($status, ContentNodeRules::STATUSES, true)) {
            throw ContentNodeRejected::because('"' . $status . '" is not a status');
        }

        if (!in_array($visibility, ContentNodeRules::VISIBILITIES, true)) {
            throw ContentNodeRejected::because('"' . $visibility . '" is not a visibility');
        }

        $parent = null;

        if ($parentId !== null) {
            $parent = $this->store->find($parentId);

            if ($parent === null) {
                throw ContentNodeRejected::because('the parent does not exist');
            }
        }

        $this->rules->assertCanAttach($type, $parent);

        $id = $this->newId();

        $node = new ContentNode(
            id: $id,
            type: $type,
            parentId: $parent?->id,
            rootId: $parent === null ? $id : $parent->rootId,
            depth: $parent === null ? 0 : $parent->depth + 1,
            authorId: $authorId,
            status: $status,
            visibility: $visibility,
            locale: $locale,
            bodyText: $bodyText,
        );

        return $this->transactions->run(function () use ($node): ContentNode {
            $this->store->insert($node);
            $this->publish($node, ['created'], false);

            return $node;
        });
    }

    /**
     * @throws ContentNodeRejected
     */
    public function transitionStatus(string $id, string $to): ContentNode
    {
        $node = $this->requireNode($id);

        $this->rules->assertStatusTransition($node->status, $to);

        $updated = new ContentNode(
            id: $node->id,
            type: $node->type,
            parentId: $node->parentId,
            rootId: $node->rootId,
            depth: $node->depth,
            authorId: $node->authorId,
            status: $to,
            visibility: $node->visibility,
            locale: $node->locale,
            bodyText: $node->bodyText,
        );

        $becameNonPublic = $this->wasPublic($node) && !$this->wasPublic($updated);

        return $this->transactions->run(function () use ($updated, $becameNonPublic): ContentNode {
            $this->store->update($updated);
            $this->publish($updated, ['status'], $becameNonPublic);

            return $updated;
        });
    }

    /**
     * @throws ContentNodeRejected
     */
    public function transitionVisibility(string $id, string $to): ContentNode
    {
        $node = $this->requireNode($id);

        $this->rules->assertVisibilityTransition($node->visibility, $to);

        $updated = new ContentNode(
            id: $node->id,
            type: $node->type,
            parentId: $node->parentId,
            rootId: $node->rootId,
            depth: $node->depth,
            authorId: $node->authorId,
            status: $node->status,
            visibility: $to,
            locale: $node->locale,
            bodyText: $node->bodyText,
        );

        $becameNonPublic = $this->wasPublic($node) && !$this->wasPublic($updated);

        return $this->transactions->run(function () use ($updated, $becameNonPublic): ContentNode {
            $this->store->update($updated);
            $this->publish($updated, ['visibility'], $becameNonPublic);

            return $updated;
        });
    }

    /**
     * @throws ContentNodeRejected
     */
    public function move(string $id, ?string $newParentId): ContentNode
    {
        $node = $this->requireNode($id);

        if ($this->store->hasChildren($id)) {
            throw ContentNodeRejected::because('a node with children cannot be moved');
        }

        $parent = null;

        if ($newParentId !== null) {
            $parent = $this->store->find($newParentId);

            if ($parent === null) {
                throw ContentNodeRejected::because('the new parent does not exist');
            }

            $this->rules->assertNoCycle($id, [$parent->id, ...$this->store->ancestorIds($parent->id)]);
        }

        $this->rules->assertCanAttach($node->type, $parent);

        $updated = new ContentNode(
            id: $node->id,
            type: $node->type,
            parentId: $parent?->id,
            rootId: $parent === null ? $node->id : $parent->rootId,
            depth: $parent === null ? 0 : $parent->depth + 1,
            authorId: $node->authorId,
            status: $node->status,
            visibility: $node->visibility,
            locale: $node->locale,
            bodyText: $node->bodyText,
        );

        return $this->transactions->run(function () use ($updated): ContentNode {
            $this->store->update($updated);
            $this->publish($updated, ['parent_id'], false);

            return $updated;
        });
    }

    private function requireNode(string $id): ContentNode
    {
        $node = $this->store->find($id);

        if ($node === null) {
            throw ContentNodeRejected::because('the node does not exist');
        }

        return $node;
    }

    private function wasPublic(ContentNode $node): bool
    {
        return $node->status === 'published' && $node->visibility === 'public';
    }

    /**
     * @param list<string> $changedFields
     */
    private function publish(ContentNode $node, array $changedFields, bool $becameNonPublic): void
    {
        // The thread's root locale is what a cached page is keyed by; the node's own locale is the
        // right one for its own representation and the safe superset here.
        $this->bus->publish(new ResourceChange(
            resourceType: $node->type->value,
            resourceId: $node->id,
            locales: [$node->locale],
            changedFields: $changedFields,
            becameNonPublic: $becameNonPublic,
        ));
    }

    private function newId(): string
    {
        if (is_callable($this->idGenerator)) {
            return (string) ($this->idGenerator)();
        }

        return (string) random_int(1, 2 ** 62);
    }
}
