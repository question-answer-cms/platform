<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Immutable parsed JSON-RPC 2.0 request or notification message (MCP-001).
 */
final readonly class McpJsonRpcRequest
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public string $method,
        public int|string|null $id,
        public array $params,
        public bool $hasId,
    ) {
    }

    public function isNotification(): bool
    {
        return !$this->hasId;
    }
}
