<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Taxonomy;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for taxonomy.
 *
 * The listing query joins `content_nodes` directly rather than calling into the Questions module: the
 * module boundary forbids the import, and a topic listing only needs two columns from that table.
 */
final class DatabaseTaxonomyStore implements TaxonomyStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function slugExists(string $locale, string $slug, ?string $exceptId = null): bool
    {
        $row = $this->connection->fetchOne(
            'SELECT COUNT(*) AS matches FROM topics WHERE locale = ? AND slug = ?' . ($exceptId === null ? '' : ' AND id <> ?'),
            $exceptId === null ? [$locale, $slug] : [$locale, $slug, $exceptId]
        );

        return (int) ($row['matches'] ?? 0) > 0;
    }

    public function createTopic(string $id, string $locale, string $slug, string $name, ?string $description): void
    {
        $now = $this->now();

        $this->connection->execute(
            'INSERT INTO topics (id, locale, slug, name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $locale, $slug, $name, $description, $now, $now]
        );
    }

    public function createCollection(string $id, string $locale, string $slug, string $title, ?string $description, bool $curated): void
    {
        $now = $this->now();

        $this->connection->execute(
            'INSERT INTO collections (id, locale, slug, title, description, curated, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $locale, $slug, $title, $description, $curated ? 1 : 0, $now, $now]
        );
    }

    public function attachQuestion(string $topicId, string $questionId): void
    {
        $this->connection->execute(
            'INSERT INTO question_topics (topic_id, question_id, created_at) VALUES (?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE topic_id = topic_id',
            [$topicId, $questionId, $this->now()]
        );
    }

    public function attachToCollection(string $collectionId, string $questionId, int $position): void
    {
        $this->connection->execute(
            'INSERT INTO collection_questions (collection_id, question_id, position, created_at) VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE position = VALUES(position)',
            [$collectionId, $questionId, $position, $this->now()]
        );
    }

    public function questionsInTopic(string $topicId, ?string $afterId, int $limit): QuestionPage
    {
        $limit = max(1, min($limit, 100));

        $sql = 'SELECT qt.question_id FROM question_topics qt '
            . 'INNER JOIN content_nodes cn ON cn.id = qt.question_id '
            . 'WHERE qt.topic_id = ? AND cn.status = ? AND cn.visibility = ? AND cn.deleted_at IS NULL';

        $parameters = [$topicId, 'published', 'public'];

        if ($afterId !== null && $afterId !== '') {
            $sql .= ' AND qt.question_id > ?';
            $parameters[] = $afterId;
        }

        // One extra row tells us whether a next page exists without a second count query.
        $sql .= ' ORDER BY qt.question_id ASC LIMIT ' . ($limit + 1);

        $rows = $this->connection->fetchAll($sql, $parameters);

        $ids = array_map(static fn (array $row): string => (string) $row['question_id'], $rows);
        $hasMore = count($ids) > $limit;

        if ($hasMore) {
            $ids = array_slice($ids, 0, $limit);
        }

        return new QuestionPage($ids, $hasMore ? $ids[count($ids) - 1] : null);
    }

    public function questionCountInTopic(string $topicId): int
    {
        $row = $this->connection->fetchOne(
            'SELECT COUNT(*) AS total FROM question_topics qt '
            . 'INNER JOIN content_nodes cn ON cn.id = qt.question_id '
            . 'WHERE qt.topic_id = ? AND cn.status = ? AND cn.visibility = ? AND cn.deleted_at IS NULL',
            [$topicId, 'published', 'public']
        );

        return (int) ($row['total'] ?? 0);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function topic(string $id): ?array
    {
        return $this->connection->fetchOne('SELECT * FROM topics WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function collection(string $id): ?array
    {
        return $this->connection->fetchOne('SELECT * FROM collections WHERE id = ?', [$id]);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
