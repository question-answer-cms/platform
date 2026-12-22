<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Persistence contract for unpublished MCP draft proposals (MCP-004, SEC-E-02).
 */
interface McpDraftStore
{
    public function save(McpDraftRecord $draft): void;

    public function findById(string $draftId): ?McpDraftRecord;

    /**
     * @return list<McpDraftRecord>
     */
    public function listAll(): array;
}
