<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use RuntimeException;

/**
 * Typed JSON-RPC 2.0 protocol or policy error raised by an MCP method handler (MCP-002).
 */
final class McpRpcException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $rpcCode,
        string $message,
        public readonly int $httpStatus = 200,
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $rpcCode);
    }
}
