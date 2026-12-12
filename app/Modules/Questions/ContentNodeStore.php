<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * Persistence for content nodes, as the domain needs it.
 *
 * Narrow on purpose: the domain service decides *whether* a write may happen, and this interface only
 * says how to load, insert and update. An in-memory implementation makes the service testable without
 * a database; the SQL implementation stays a thin adapter.
 */
interface ContentNodeStore
{
    public function find(string $id): ?ContentNode;

    public function insert(ContentNode $node): void;

    /**
     * Whether the node has any children. A subtree move would need every descendant rewritten.
     */
    public function hasChildren(string $id): bool;

    public function update(ContentNode $node): void;

    /**
     * The node and every ancestor, nearest first. Used for cycle checks on a move.
     *
     * @return list<string>
     */
    public function ancestorIds(string $id): array;
}
