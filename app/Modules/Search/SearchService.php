<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * Full-text search over questions and answers.
 *
 * Three properties matter more than the ranking:
 *
 * 1. **What the actor may see.** The visibility predicate is in SQL, not a PHP filter after the
 *    query: public+published for everyone, plus the actor's own published private or unlisted
 *    content. A row the actor may not see is never returned by the database, so a caller cannot
 *    forget a filter.
 * 2. **Bounded query length.** A search box is an entry point; a 1 MB query is a denial-of-service
 *    against the full-text parser. Over the limit is refused, not truncated silently, so the user
 *    knows their query did not run as written.
 * 3. **Injection-shaped input is data.** The query is a bound parameter in NATURAL LANGUAGE MODE,
 *    where the boolean operators have no syntax - `' OR 1=1 --` is a phrase to search for, not a
 *    clause. The test asserts the table still exists after such a query.
 *
 * The same statements run on MySQL 8.4 and MariaDB 10.11: `MATCH (...) AGAINST (? IN NATURAL
 * LANGUAGE MODE)` is supported by both, and the FULLTEXT index on (title, body_text) exists from
 * the search index migration.
 */
final class SearchService
{
    public const MAX_QUERY_LENGTH = 200;

    public const MAX_LIMIT = 50;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array{id: string, type: string, title: string|null, snippet: string, relevance: float, score: int, authorId: string, locale: string, visibility: string, createdAt: string}>
     *
     * @throws SearchRejected When the query is longer than the bound.
     */
    public function search(Actor $actor, string $query, int $limit = 20, int $offset = 0): array
    {
        $query = $this->normalise($query);

        if ($query === '') {
            return [];
        }

        $limit = max(1, min($limit, self::MAX_LIMIT));
        $offset = max(0, $offset);

        $actorId = $actor->userId ?? '';

        $rows = $this->connection->fetchAll(
            'SELECT id, type, title, body_text, author_id, locale, visibility, score, created_at, '
            . 'MATCH(title, body_text) AGAINST (? IN NATURAL LANGUAGE MODE) AS relevance '
            . 'FROM content_nodes '
            . "WHERE MATCH(title, body_text) AGAINST (? IN NATURAL LANGUAGE MODE) "
            . "AND type IN ('question', 'answer') AND deleted_at IS NULL "
            . "AND ((status = 'published' AND visibility = 'public') "
            . "OR (author_id = ? AND status = 'published' AND visibility IN ('unlisted', 'private'))) "
            . 'ORDER BY relevance DESC, id ASC '
            . 'LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$query, $query, $actorId]
        );

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'id' => (string) $row['id'],
                'type' => (string) $row['type'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'snippet' => $this->snippet((string) $row['body_text']),
                'relevance' => (float) $row['relevance'],
                'score' => (int) $row['score'],
                'authorId' => (string) $row['author_id'],
                'locale' => (string) $row['locale'],
                'visibility' => (string) $row['visibility'],
                'createdAt' => (string) $row['created_at'],
            ];
        }

        return $results;
    }

    /**
     * Trim, strip control characters and collapse whitespace.
     *
     * @throws SearchRejected When the normalised query exceeds the bound.
     */
    public function normalise(string $query): string
    {
        $query = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $query) ?? $query;
        $query = preg_replace('/\s+/', ' ', $query) ?? $query;
        $query = trim($query);

        if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            throw SearchRejected::because('the query must be at most ' . self::MAX_QUERY_LENGTH . ' characters');
        }

        return $query;
    }

    private function snippet(string $body): string
    {
        $body = trim($body);

        if (mb_strlen($body) <= 160) {
            return $body;
        }

        return mb_substr($body, 0, 160) . '…';
    }
}
