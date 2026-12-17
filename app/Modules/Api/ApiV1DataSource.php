<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Persistence and query boundary for /api/v1 resource endpoints (API-001).
 */
interface ApiV1DataSource
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listQuestions(?string $locale = null): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findQuestion(string $id): ?array;

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function createQuestion(array $payload): array;

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|null
     */
    public function updateQuestion(string $id, array $payload): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listAnswers(string $questionId): array;

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function createAnswer(string $questionId, array $payload): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findAnswer(string $id): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listClarifications(string $questionId): array;

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function createClarification(string $questionId, array $payload): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listTopics(): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findTopic(string $slug): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function search(string $query, ?string $locale = null): array;
}
