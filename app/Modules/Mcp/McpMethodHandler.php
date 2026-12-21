<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Http\Request;

/**
 * Handler for a single JSON-RPC 2.0 MCP method (e.g. tools/list, tools/call) (MCP-001).
 */
interface McpMethodHandler
{
    /**
     * Execute the MCP method and return the JSON-RPC `result` object array.
     *
     * @return array<string, mixed>
     */
    public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array;
}
