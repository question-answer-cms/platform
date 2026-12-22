<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Immutable result of a single MCP 2025-03-26 conformance assertion (MCP-006).
 */
final readonly class McpConformanceResult
{
    public function __construct(
        public string $id,
        public string $description,
        public bool $passed,
        public string $detail = '',
    ) {
    }
}
