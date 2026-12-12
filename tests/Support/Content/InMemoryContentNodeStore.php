<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Modules\Questions\ContentNode;
use QuestionAnswer\Modules\Questions\ContentNodeStore;

/**
 * An in-memory content tree, so the service's rules are tested without a database.
 */
final class InMemoryContentNodeStore implements ContentNodeStore
{
    /**
     * @var array<string, ContentNode>
     */
    private array $nodes = [];

    public int $inserts = 0;

    public int $updates = 0;

    public function find(string $id): ?ContentNode
    {
        return $this->nodes[$id] ?? null;
    }

    public function insert(ContentNode $node): void
    {
        $this->nodes[$node->id] = $node;
        $this->inserts++;
    }

    public function update(ContentNode $node): void
    {
        $this->nodes[$node->id] = $node;
        $this->updates++;
    }

    public function hasChildren(string $id): bool
    {
        foreach ($this->nodes as $node) {
            if ($node->parentId === $id) {
                return true;
            }
        }

        return false;
    }

    public function ancestorIds(string $id): array
    {
        $ancestors = [];
        $current = $this->nodes[$id] ?? null;

        while ($current !== null && $current->parentId !== null) {
            $ancestors[] = $current->parentId;
            $current = $this->nodes[$current->parentId] ?? null;
        }

        return $ancestors;
    }

    public function count(): int
    {
        return count($this->nodes);
    }
}
