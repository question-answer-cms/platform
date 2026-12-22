<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Auth\Actor;

/**
 * Verified caller identity and token metadata after MCP authorization (MCP-003).
 */
final readonly class McpAuthorizedContext
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public Actor $actor,
        public ?string $tokenId,
        public array $scopes,
    ) {
    }
}
