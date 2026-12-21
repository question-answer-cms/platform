<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable public question record exposed by read-only MCP tools/resources (MCP-002).
 */
final readonly class McpQuestionRecord
{
    /**
     * @param list<string> $topics
     * @param list<string> $publishedLocales
     */
    public function __construct(
        public string $id,
        public string $slug,
        public string $locale,
        public string $title,
        public string $body,
        public string $authorName,
        public Visibility $visibility,
        public string $updatedAt,
        public array $topics = [],
        public array $publishedLocales = [],
        public string $translationStatus = 'published',
        public int $answerCount = 0,
    ) {
    }
}
