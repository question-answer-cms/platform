<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Loads a whole thread in two queries, whatever its size.
 *
 * One query fetches every node by `root_id`, and one batched query fetches the authors. A thread is
 * the most-read page on a Q&A site and the most tempting place to put an N+1: resolving each node's
 * author in the loop would turn a 200-node thread into 201 queries. The test asserts the count, not
 * just the output, because the same output is easy to produce the wrong way.
 */
final class ThreadLoader
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array{
     *     id: string,
     *     type: string,
     *     parentId: string|null,
     *     depth: int,
     *     authorId: string,
     *     authorName: string,
     *     status: string,
     *     visibility: string,
     *     locale: string,
     *     bodyText: string,
     *     score: int,
     *     createdAt: string,
     *     updatedAt: string
     * }>
     */
    public function load(string $rootId, bool $includeHidden = false): array
    {
        $sql = 'SELECT id, type, parent_id, depth, author_id, status, visibility, locale, body_text, score, created_at, updated_at '
            . 'FROM content_nodes WHERE root_id = ? AND deleted_at IS NULL';

        if (!$includeHidden) {
            $sql .= " AND status = 'published' AND visibility = 'public'";
        }

        $sql .= ' ORDER BY depth ASC, id ASC';

        $rows = $this->connection->fetchAll($sql, [$rootId]);

        if ($rows === []) {
            return [];
        }

        $authorIds = [];

        foreach ($rows as $row) {
            $authorIds[(string) $row['author_id']] = true;
        }

        $ids = array_keys($authorIds);
        $authors = [];

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $userRows = $this->connection->fetchAll(
            'SELECT id, display_name FROM users WHERE id IN (' . $placeholders . ')',
            array_map(static fn (int|string $id): string => (string) $id, $ids)
        );

        foreach ($userRows as $user) {
            $authors[(string) $user['id']] = (string) $user['display_name'];
        }

        $nodes = [];

        foreach ($rows as $row) {
            $authorId = (string) $row['author_id'];

            $nodes[] = [
                'id' => (string) $row['id'],
                'type' => (string) $row['type'],
                'parentId' => $row['parent_id'] === null ? null : (string) $row['parent_id'],
                'depth' => (int) $row['depth'],
                'authorId' => $authorId,
                'authorName' => $authors[$authorId] ?? '[deleted]',
                'status' => (string) $row['status'],
                'visibility' => (string) $row['visibility'],
                'locale' => (string) $row['locale'],
                'bodyText' => (string) $row['body_text'],
                'score' => (int) $row['score'],
                'createdAt' => (string) $row['created_at'],
                'updatedAt' => (string) $row['updated_at'],
            ];
        }

        return $nodes;
    }
}
