<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable answer / clarification record exposed in MCP answer threads (MCP-002).
 */
final readonly class McpAnswerRecord
{
    /**
     * @param list<array{id: string, authorName: string, body: string, updatedAt: string, visibility: Visibility}> $clarifications
     */
    public function __construct(
        public string $id,
        public string $questionId,
        public string $locale,
        public string $body,
        public string $authorName,
        public Visibility $visibility,
        public bool $accepted,
        public string $updatedAt,
        public string $translationStatus = 'published',
        public array $clarifications = [],
    ) {
    }
}
