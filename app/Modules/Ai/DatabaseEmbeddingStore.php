<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * Relational database `AiEmbeddingStore` over `Contracts\Database\Connection` (AI-006).
 *
 * Keeps embeddings in the existing MySQL 8.4 LTS / MariaDB 10.11 LTS database with
 * parameterized queries (`SEC-C-01`) — no external vector database required.
 */
final class DatabaseEmbeddingStore implements AiEmbeddingStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Portable MySQL 8.4 LTS / MariaDB 10.11 LTS DDL for storing embeddings in SQL.
     */
    public static function schemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS ai_embeddings (
    content_id VARCHAR(64) NOT NULL,
    locale VARCHAR(35) NOT NULL,
    model VARCHAR(128) NOT NULL,
    vector_json TEXT NOT NULL,
    content_hash CHAR(64) NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (content_id, locale)
)
SQL;
    }

    public function upsert(AiEmbeddingVector $vector): void
    {
        $encoded = json_encode($vector->values, JSON_THROW_ON_ERROR);

        $this->connection->execute(
            'DELETE FROM ai_embeddings WHERE content_id = :content_id AND locale = :locale',
            [
                'content_id' => $vector->contentId,
                'locale' => $vector->locale,
            ],
        );

        $this->connection->execute(
            'INSERT INTO ai_embeddings (content_id, locale, model, vector_json, content_hash, updated_at) VALUES (:content_id, :locale, :model, :vector_json, :content_hash, :updated_at)',
            [
                'content_id' => $vector->contentId,
                'locale' => $vector->locale,
                'model' => $vector->model,
                'vector_json' => $encoded,
                'content_hash' => $vector->contentHash,
                'updated_at' => $vector->updatedAt,
            ],
        );
    }

    public function deleteByContentId(string $contentId): void
    {
        $this->connection->execute(
            'DELETE FROM ai_embeddings WHERE content_id = :content_id',
            ['content_id' => $contentId],
        );
    }

    public function findByLocale(string $locale, int $limit = 1000): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be >= 1.');
        }

        $rows = $this->connection->fetchAll(
            'SELECT content_id, locale, model, vector_json, content_hash, updated_at FROM ai_embeddings WHERE locale = :locale ORDER BY content_id ASC LIMIT ' . $limit,
            ['locale' => $locale],
        );

        $vectors = [];
        foreach ($rows as $row) {
            $decoded = is_string($row['vector_json'] ?? null)
                ? json_decode($row['vector_json'], true)
                : null;

            if (!is_array($decoded) || $decoded === []) {
                continue;
            }

            $floats = [];
            foreach ($decoded as $val) {
                if (is_int($val) || is_float($val)) {
                    $floats[] = (float) $val;
                }
            }

            if ($floats === []) {
                continue;
            }

            $contentId = is_string($row['content_id'] ?? null) ? $row['content_id'] : '';
            $rowLocale = is_string($row['locale'] ?? null) ? $row['locale'] : $locale;
            $model = is_string($row['model'] ?? null) ? $row['model'] : '';
            $hash = is_string($row['content_hash'] ?? null) ? $row['content_hash'] : '';
            $updatedAt = is_numeric($row['updated_at'] ?? null) ? (int) $row['updated_at'] : 1;

            if ($contentId === '' || $model === '') {
                continue;
            }

            $vectors[] = new AiEmbeddingVector(
                contentId: $contentId,
                locale: $rowLocale,
                model: $model,
                values: $floats,
                contentHash: $hash,
                updatedAt: max(1, $updatedAt),
            );
        }

        return $vectors;
    }

    public function countByLocale(string $locale): int
    {
        $row = $this->connection->fetchOne(
            'SELECT COUNT(*) AS cnt FROM ai_embeddings WHERE locale = :locale',
            ['locale' => $locale],
        );

        return is_numeric($row['cnt'] ?? null) ? (int) $row['cnt'] : 0;
    }
}
