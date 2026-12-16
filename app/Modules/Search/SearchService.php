<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * Full-text search over questions and answers, with ranking filters and keyset pagination.
 *
 * The properties from SEARCH-001 still hold: the visibility predicate is in SQL, the query length is
 * bounded, and the query is a bound parameter in NATURAL LANGUAGE MODE (boolean operators have no
 * syntax there). What changed here:
 *
 * 1. **The actor sees their own content in any status** (except deleted), not only published: an
 *    author can find their own draft or moderated question, which is what makes a status filter
 *    meaningful. Everyone else still sees only published public content.
 * 2. **Filters** narrow the result set in SQL: topic (by the root question's topics, so an answer
 *    under a tagged question matches too), status, created date range and answered state.
 * 3. **Keyset pagination** orders by `(relevance DESC, id ASC)` and seeks past the last row with a
 *    cursor, rather than an OFFSET. OFFSET shifts when content is added before the page; the cursor
 *    does not. The id tiebreak makes equal-relevance rows a total order.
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
            . 'AND ((status = \'published\' AND visibility = \'public\') OR author_id = ?) '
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
     * Ranked, filtered search with keyset pagination.
     *
     * @throws SearchRejected When the query, a filter or the cursor is invalid.
     */
    public function searchFiltered(Actor $actor, SearchQuery $query): SearchPage
    {
        $text = $this->normalise($query->text);

        if ($text === '') {
            return new SearchPage([], null, false);
        }

        $limit = max(1, min($query->limit, self::MAX_LIMIT));
        $actorId = $actor->userId ?? '';

        // Rank by a row-local relevance: title occurrences weigh 3, body occurrences 1, using DIV so
        // the score is an exact integer. The engine's natural-language relevance cannot be used for
        // a keyset: adding ANY row changes the corpus statistics and so rescales every existing
        // score, which makes a cursor on that score skip or repeat rows. FULLTEXT still decides what
        // matches; the score decides only the order, and depends on nothing but that row and the query.
        $terms = $this->terms($text);
        $relevanceParts = [];
        $relevanceParams = [];

        foreach ($terms as $term) {
            $relevanceParts[] = '(3 * ((CHAR_LENGTH(LOWER(COALESCE(title, \'\'))) - CHAR_LENGTH(REPLACE(LOWER(COALESCE(title, \'\')), ?, \'\'))) DIV CHAR_LENGTH(?))'
                . ' + ((CHAR_LENGTH(LOWER(body_text)) - CHAR_LENGTH(REPLACE(LOWER(body_text), ?, \'\'))) DIV CHAR_LENGTH(?)))';
            array_push($relevanceParams, $term, $term, $term, $term);
        }

        $relevanceExpression = $relevanceParts === [] ? '0' : implode(' + ', $relevanceParts);

        $conditions = [
            'MATCH(title, body_text) AGAINST (? IN NATURAL LANGUAGE MODE)',
            "type IN ('question', 'answer')",
            'deleted_at IS NULL',
            "((status = 'published' AND visibility = 'public') OR author_id = ?)",
        ];
        $params = array_merge($relevanceParams, [$text, $actorId]);

        if ($query->locale !== null) {
            $conditions[] = 'locale = ?';
            $params[] = LocaleTextNormalizer::canonicalLocale($query->locale);
        }

        if ($query->status !== 'any') {
            $conditions[] = 'status = ?';
            $params[] = $query->status;
        }

        if ($query->createdAfter !== null) {
            $conditions[] = 'created_at >= ?';
            $params[] = $query->createdAfter . ' 00:00:00';
        }

        if ($query->createdBefore !== null) {
            $nextDay = (new \DateTimeImmutable($query->createdBefore))->modify('+1 day');
            $conditions[] = 'created_at < ?';
            $params[] = $nextDay->format('Y-m-d') . ' 00:00:00';
        }

        if ($query->topic !== null) {
            // The topic belongs to the question; an answer matches it through its root question.
            $conditions[] = 'EXISTS (SELECT 1 FROM question_topics qt INNER JOIN topics t ON t.id = qt.topic_id '
                . 'WHERE qt.question_id = content_nodes.root_id AND t.slug = ?)';
            $params[] = $query->topic;
        }

        if ($query->answered !== 'any') {
            $conditions[] = "type = 'question'";
            $conditions[] = $query->answered === 'answered' ? 'answer_count > 0' : 'answer_count = 0';
        }

        $sql = 'SELECT id, type, title, body_text, author_id, locale, visibility, status, score, answer_count, created_at, relevance '
            . 'FROM (SELECT id, type, title, body_text, author_id, locale, visibility, status, score, answer_count, created_at, '
            . $relevanceExpression . ' AS relevance '
            . 'FROM content_nodes WHERE ' . implode(' AND ', $conditions) . ') AS ranked';

        if ($query->cursor !== null) {
            [$relevance, $id] = $this->decodeCursor($query->cursor);

            // The score is an integer; bound as its decimal string the comparison and the equality
            // tie branch are exact on both MySQL and MariaDB.
            $sql .= ' WHERE (relevance < ? OR (relevance = ? AND id > ?))';
            $params[] = (string) $relevance;
            $params[] = (string) $relevance;
            $params[] = $id;
        }

        $sql .= ' ORDER BY relevance DESC, id ASC LIMIT ' . ($limit + 1);

        $rows = $this->connection->fetchAll($sql, $params);

        $hasMore = count($rows) > $limit;
        $pageRows = array_slice($rows, 0, $limit);

        $results = [];

        foreach ($pageRows as $row) {
            $results[] = [
                'id' => (string) $row['id'],
                'type' => (string) $row['type'],
                'title' => $row['title'] === null ? null : (string) $row['title'],
                'snippet' => $this->snippet((string) $row['body_text']),
                'relevance' => (float) $row['relevance'],
                'score' => (int) $row['score'],
                'answerCount' => (int) $row['answer_count'],
                'authorId' => (string) $row['author_id'],
                'locale' => (string) $row['locale'],
                'visibility' => (string) $row['visibility'],
                'status' => (string) $row['status'],
                'createdAt' => (string) $row['created_at'],
            ];
        }

        $nextCursor = null;

        if ($hasMore && $results !== []) {
            $last = $results[count($results) - 1];
            $nextCursor = $this->encodeCursor((int) $last['relevance'], $last['id']);
        }

        return new SearchPage($results, $nextCursor, $hasMore);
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

    private function encodeCursor(int $relevance, string $id): string
    {
        $json = json_encode(['relevance' => $relevance, 'id' => $id], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Split the query into the terms the full-text index can match, in a deterministic order.
     *
     * @return list<string>
     */
    private function terms(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [];
        }

        $terms = [];

        foreach ($parts as $part) {
            if (mb_strlen($part) >= 3) {
                $terms[] = $part;
            }
        }

        return array_slice(array_values(array_unique($terms)), 0, 8);
    }

    /**
     * @return array{0: int, 1: string}
     *
     * @throws SearchRejected
     */
    private function decodeCursor(string $cursor): array
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if (!is_string($decoded)) {
            throw SearchRejected::because('the cursor is not valid');
        }

        $data = json_decode($decoded, true);

        if (!is_array($data) || !isset($data['relevance'], $data['id']) || !is_numeric($data['relevance']) || !is_string($data['id']) || preg_match('/^\d+$/', $data['id']) !== 1) {
            throw SearchRejected::because('the cursor is not valid');
        }

        return [(int) $data['relevance'], $data['id']];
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
