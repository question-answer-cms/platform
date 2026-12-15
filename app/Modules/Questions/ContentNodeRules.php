<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * The structural rules of a thread, as pure functions.
 *
 * Keeping them out of the service means every rule has a test that does not need a database, and the
 * service reads as a sequence of steps rather than a wall of conditionals.
 *
 * The parent table is deliberately a **whitelist**: a type that is not listed as a permitted parent
 * is refused, so a type added later inherits the safe answer (no) rather than the permissive one.
 */
final class ContentNodeRules
{
    /**
     * Which parent types each type may hang beneath. A question has none: it is a root.
     *
     * - an **answer** answers a question;
     * - a **clarification** asks about a question or an answer;
     * - a **comment** may hang anywhere a reader can respond;
     * - a **reply** is always a reply to a comment or a clarification.
     *
     * @var array<string, list<ContentNodeType>>
     */
    public const ALLOWED_PARENTS = [
        'question' => [],
        'answer' => [ContentNodeType::Question],
        'clarification' => [ContentNodeType::Question, ContentNodeType::Answer, ContentNodeType::Clarification],
        'comment' => [ContentNodeType::Question, ContentNodeType::Answer, ContentNodeType::Clarification, ContentNodeType::Reply],
        'reply' => [ContentNodeType::Comment, ContentNodeType::Clarification],
    ];

    /**
     * Statuses a node may be in.
     *
     * @var list<string>
     */
    public const STATUSES = ['draft', 'published', 'moderated', 'deleted'];

    /**
     * Allowed status transitions, matching the schema's CHECK (draft, published, moderated, deleted).
     * Anything else — publishing a deleted node, deleting a draft twice —
     * is refused rather than silently coerced.
     *
     * @var array<string, list<string>>
     */
    public const STATUS_TRANSITIONS = [
        'draft' => ['published', 'deleted'],
        'published' => ['moderated', 'deleted'],
        'moderated' => ['published', 'deleted'],
        'deleted' => [],
    ];

    /**
     * @var list<string>
     */
    public const VISIBILITIES = ['public', 'unlisted', 'private'];

    /**
     * @var array<string, list<string>>
     */
    public const VISIBILITY_TRANSITIONS = [
        'public' => ['unlisted', 'private'],
        'unlisted' => ['public', 'private'],
        'private' => ['public', 'unlisted'],
    ];

    /**
     * @throws ContentNodeRejected
     */
    public function assertCanAttach(ContentNodeType $child, ?ContentNode $parent): void
    {
        if ($child->isRoot()) {
            if ($parent !== null) {
                throw ContentNodeRejected::because('a question is a root and cannot have a parent');
            }

            return;
        }

        if ($parent === null) {
            throw ContentNodeRejected::because('a ' . $child->value . ' requires a parent');
        }

        if ($parent->type->isRoot() && $child === ContentNodeType::Question) {
            throw ContentNodeRejected::because('a question cannot hang beneath a question');
        }

        if (!in_array($parent->type, self::ALLOWED_PARENTS[$child->value], true)) {
            throw ContentNodeRejected::because(
                'a ' . $child->value . ' cannot hang beneath a ' . $parent->type->value
            );
        }

        if ($parent->depth + 1 > $child->maxDepth()) {
            throw ContentNodeRejected::because('a ' . $child->value . ' cannot go deeper than ' . $child->maxDepth());
        }
    }

    /**
     * A move is legal only when the new parent is not the node itself and not one of its own
     * descendants: otherwise the thread becomes a cycle that every ancestor walk will spin on.
     *
     * @param list<string> $newParentAncestorIds The new parent and everything above it.
     *
     * @throws ContentNodeRejected
     */
    public function assertNoCycle(string $nodeId, array $newParentAncestorIds): void
    {
        if (in_array($nodeId, $newParentAncestorIds, true)) {
            throw ContentNodeRejected::because('a node cannot be moved beneath itself or its own descendant');
        }
    }

    /**
     * @throws ContentNodeRejected
     */
    public function assertRootConsistency(ContentNode $node, ContentNode $parent): void
    {
        if ($node->rootId !== $parent->rootId) {
            throw ContentNodeRejected::because('a child must share its parent\'s root');
        }

        if ($node->depth !== $parent->depth + 1) {
            throw ContentNodeRejected::because('a child\'s depth must be its parent\'s depth plus one');
        }
    }

    /**
     * @throws ContentNodeRejected
     */
    public function assertStatusTransition(string $from, string $to): void
    {
        if (!in_array($to, self::STATUSES, true)) {
            throw ContentNodeRejected::because('"' . $to . '" is not a status');
        }

        if (!in_array($to, self::STATUS_TRANSITIONS[$from] ?? [], true)) {
            throw ContentNodeRejected::because('a node cannot move from ' . $from . ' to ' . $to);
        }
    }

    /**
     * @throws ContentNodeRejected
     */
    public function assertVisibilityTransition(string $from, string $to): void
    {
        if (!in_array($to, self::VISIBILITIES, true)) {
            throw ContentNodeRejected::because('"' . $to . '" is not a visibility');
        }

        if (!in_array($to, self::VISIBILITY_TRANSITIONS[$from] ?? [], true)) {
            throw ContentNodeRejected::because('a node cannot move from ' . $from . ' to ' . $to . ' visibility');
        }
    }

    public function isPublicVisibility(string $visibility): bool
    {
        return $visibility === 'public';
    }
}
