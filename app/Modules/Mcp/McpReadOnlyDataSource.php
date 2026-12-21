<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Read-only data source feeding MCP tools and resources (MCP-002).
 *
 * Implementations should return only public records, and McpReadOnlyRegistry
 * independently enforces Visibility::PUBLIC fail-closed on every returned item.
 */
interface McpReadOnlyDataSource
{
    /**
     * @return list<McpQuestionRecord>
     */
    public function searchQuestions(string $query, string $locale, int $limit): array;

    public function findQuestion(string $idOrSlug, string $locale): ?McpQuestionRecord;

    /**
     * @return list<McpAnswerRecord>
     */
    public function findAnswerThread(string $questionId, string $locale): array;

    /**
     * @return list<McpTopicRecord>
     */
    public function listTopics(string $locale, int $limit): array;
}
