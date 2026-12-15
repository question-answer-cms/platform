<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Related questions by shared topics and full-text similarity.
 *
 * The ordering is **deterministic**: shared topics first, then similarity, then the node id. Without
 * the id tiebreak, two questions with the same score swap places between requests, and a cached or
 * paginated list stops being stable.
 *
 * A related list may only contain publicly visible questions: a private, unlisted or moderated node
 * appearing as "related" leaks its existence and its title, which is exactly what its visibility was
 * meant to prevent.
 */
final class RelatedQuestions
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array{id: string, sharedTopics: int, similarity: float}>
     */
    public function forQuestion(string $questionId, int $limit = 5): array
    {
        $limit = max(1, min($limit, 20));

        $question = $this->connection->fetchOne(
            'SELECT title, body_text FROM content_nodes WHERE id = ?',
            [$questionId]
        );

        if ($question === null) {
            return [];
        }

        $topicRows = $this->connection->fetchAll(
            'SELECT topic_id FROM question_topics WHERE question_id = ?',
            [$questionId]
        );

        $topicIds = array_map(static fn (array $row): string => (string) $row['topic_id'], $topicRows);

        $search = trim($this->plain((string) ($question['title'] ?? '') . ' ' . (string) $question['body_text']));

        $sharedTopics = '0';
        $params = [$search, $questionId];

        if ($topicIds !== []) {
            $placeholders = implode(',', array_fill(0, count($topicIds), '?'));
            $sharedTopics = '(SELECT COUNT(*) FROM question_topics qt WHERE qt.question_id = q.id AND qt.topic_id IN (' . $placeholders . '))';
            $params = array_merge($topicIds, [$search, $questionId]);
        }

        $rows = $this->connection->fetchAll(
            'SELECT q.id, ' . $sharedTopics . ' AS shared_topics, '
            . 'MATCH(q.title, q.body_text) AGAINST (? IN NATURAL LANGUAGE MODE) AS similarity '
            . 'FROM content_nodes q '
            . "WHERE q.type = 'question' AND q.id <> ? AND q.status = 'published' AND q.visibility = 'public' AND q.deleted_at IS NULL "
            . 'HAVING shared_topics > 0 OR similarity > 0 '
            . 'ORDER BY shared_topics DESC, similarity DESC, q.id ASC '
            . 'LIMIT ' . $limit,
            $params
        );

        $related = [];

        foreach ($rows as $row) {
            $related[] = [
                'id' => (string) $row['id'],
                'sharedTopics' => (int) $row['shared_topics'],
                'similarity' => (float) $row['similarity'],
            ];
        }

        return $related;
    }

    private function plain(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
    }
}
