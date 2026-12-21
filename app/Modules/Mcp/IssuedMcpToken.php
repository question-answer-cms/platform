<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * One-time MCP token issuance payload containing the plaintext secret (shown once) and stored record (MCP-003).
 */
final readonly class IssuedMcpToken
{
    public function __construct(
        public McpTokenRecord $record,
        public string $plainTextToken,
    ) {
    }
}
