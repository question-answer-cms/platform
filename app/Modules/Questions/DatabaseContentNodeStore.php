<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for content nodes.
 *
 * Thin on purpose: the rules live in `ContentNodeRules` and the sequencing in `ContentNodeService`,
 * so this class has no decisions to get wrong — only column mapping and one ancestor walk.
 */
final class DatabaseContentNodeStore implements ContentNodeStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function find(string $id): ?ContentNode
    {
        $row = $this->connection->fetchOne(
            'SELECT id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text '
            . 'FROM content_nodes WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($row === null) {
            return null;
        }

        $type = ContentNodeType::tryFrom((string) $row['type']);

        if ($type === null) {
            // An unknown type in the database is data corruption, not a content node.
            return null;
        }

        return new ContentNode(
            id: (string) $row['id'],
            type: $type,
            parentId: $row['parent_id'] === null ? null : (string) $row['parent_id'],
            rootId: (string) $row['root_id'],
            depth: (int) $row['depth'],
            authorId: (string) $row['author_id'],
            status: (string) $row['status'],
            visibility: (string) $row['visibility'],
            locale: (string) $row['locale'],
            bodyText: (string) ($row['body_text'] ?? ''),
        );
    }

    public function insert(ContentNode $node): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $node->id,
                $node->type->value,
                $node->parentId,
                $node->rootId,
                $node->depth,
                $node->authorId,
                $node->status,
                $node->visibility,
                $node->locale,
                $node->bodyText,
                $now,
                $now,
            ]
        );
    }

    public function update(ContentNode $node): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET parent_id = ?, root_id = ?, depth = ?, status = ?, visibility = ?, body_text = ?, updated_at = ? '
            . 'WHERE id = ?',
            [
                $node->parentId,
                $node->rootId,
                $node->depth,
                $node->status,
                $node->visibility,
                $node->bodyText,
                gmdate('Y-m-d H:i:s'),
                $node->id,
            ]
        );
    }

    public function hasChildren(string $id): bool
    {
        $row = $this->connection->fetchOne(
            'SELECT COUNT(*) AS children FROM content_nodes WHERE parent_id = ? AND deleted_at IS NULL',
            [$id]
        );

        return (int) ($row['children'] ?? 0) > 0;
    }

    public function ancestorIds(string $id): array
    {
        $ancestors = [];
        $current = $id;

        // Bounded: a corrupt parent chain must not become an infinite loop.
        for ($i = 0; $i < 100; $i++) {
            $row = $this->connection->fetchOne('SELECT parent_id FROM content_nodes WHERE id = ?', [$current]);

            if ($row === null || $row['parent_id'] === null) {
                break;
            }

            $parentId = (string) $row['parent_id'];
            $ancestors[] = $parentId;
            $current = $parentId;
        }

        return $ancestors;
    }
}
