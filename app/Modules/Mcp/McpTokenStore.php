<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Persistence contract for hashed MCP bearer tokens (MCP-003).
 */
interface McpTokenStore
{
    public function save(McpTokenRecord $record): void;

    public function findByHash(string $tokenHash): ?McpTokenRecord;

    public function findById(string $tokenId): ?McpTokenRecord;

    public function revoke(string $tokenId, int $revokedAt): bool;
}
