<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Exporting content as a versioned, bounded JSON document.
 *
 * **Bounded** because an export that grows without limit is a way to time out a request or exhaust
 * memory: the caller passes a limit and a record count beyond it is refused rather than streamed
 * forever. **Versioned** because an importer has to reject a format it does not understand instead of
 * guessing.
 */
final class ContentExport
{
    public const VERSION = 1;

    public const MAX_LIMIT = 10_000;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return array{version: int, exported_at: string, topics: list<array<string, mixed>>, questions: list<array<string, mixed>>}
     *
     * @throws QuestionRejected When the export would exceed the limit.
     */
    public function export(int $limit = 1000): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw QuestionRejected::because('an export limit must be between 1 and ' . self::MAX_LIMIT);
        }

        $questions = $this->connection->fetchAll(
            "SELECT id, type, parent_id, root_id, depth, author_id, status, visibility, locale, title, slug, body_text, score, answer_count, accepted_answer_id, canonical_answer_id, created_at, updated_at "
            . "FROM content_nodes WHERE type IN ('question', 'answer') AND deleted_at IS NULL ORDER BY root_id ASC, depth ASC, id ASC LIMIT " . ($limit + 1)
        );

        if (count($questions) > $limit) {
            throw QuestionRejected::because('the export exceeds the limit of ' . $limit . ' records; narrow the selection');
        }

        $ids = array_map(static fn (array $row): string => (string) $row['id'], $questions);
        $revisions = [];

        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->connection->fetchAll(
                'SELECT id, node_id, body_blocks, editor_id, created_at FROM content_revisions '
                . 'WHERE node_id IN (' . $placeholders . ') ORDER BY node_id ASC, created_at ASC, id ASC',
                $ids
            );

            foreach ($rows as $row) {
                $revisions[(string) $row['node_id']][] = [
                    'external_id' => 'revision:' . $row['id'],
                    'blocks' => json_decode((string) $row['body_blocks'], true),
                    'editor_id' => (string) $row['editor_id'],
                    'created_at' => (string) $row['created_at'],
                ];
            }
        }

        $exportedQuestions = [];

        foreach ($questions as $row) {
            $id = (string) $row['id'];

            $exportedQuestions[] = [
                'external_id' => 'node:' . $id,
                'type' => (string) $row['type'],
                'parent_external_id' => $row['parent_id'] === null ? null : 'node:' . $row['parent_id'],
                'depth' => (int) $row['depth'],
                'author_id' => (string) $row['author_id'],
                'status' => (string) $row['status'],
                'visibility' => (string) $row['visibility'],
                'locale' => (string) $row['locale'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'slug' => $row['slug'] === null ? null : (string) $row['slug'],
                'body_text' => (string) $row['body_text'],
                'revisions' => $revisions[$id] ?? [],
            ];
        }

        $topics = $this->connection->fetchAll('SELECT id, locale, slug, name, description FROM topics ORDER BY id ASC');

        $exportedTopics = [];

        foreach ($topics as $topic) {
            $exportedTopics[] = [
                'external_id' => 'topic:' . $topic['id'],
                'locale' => (string) $topic['locale'],
                'slug' => (string) $topic['slug'],
                'name' => (string) $topic['name'],
                'description' => $topic['description'] === null ? null : (string) $topic['description'],
            ];
        }

        return [
            'version' => self::VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'topics' => $exportedTopics,
            'questions' => $exportedQuestions,
        ];
    }
}
