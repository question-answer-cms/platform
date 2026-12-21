<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable topic record exposed by read-only MCP tools/resources (MCP-002).
 */
final readonly class McpTopicRecord
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $locale,
        public string $name,
        public string $description,
        public Visibility $visibility,
        public int $questionCount = 0,
        public string $translationStatus = 'published',
    ) {
    }
}
