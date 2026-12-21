<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Pinned Model Context Protocol (MCP) constants per ADR 0008 (MCP-001).
 */
final class McpProtocol
{
    public const SPEC_VERSION = '2025-03-26';

    /**
     * @var list<string>
     */
    public const SUPPORTED_VERSIONS = [self::SPEC_VERSION];

    public const JSONRPC_VERSION = '2.0';
    public const HEADER_PROTOCOL_VERSION = 'MCP-Protocol-Version';

    public const ERROR_PARSE = -32700;
    public const ERROR_INVALID_REQUEST = -32600;
    public const ERROR_METHOD_NOT_FOUND = -32601;
    public const ERROR_INVALID_PARAMS = -32602;
    public const ERROR_INTERNAL = -32603;
    public const ERROR_UNAUTHORIZED = -32001;
    public const ERROR_RESOURCE_NOT_FOUND = -32002;
    public const ERROR_FORBIDDEN = -32003;
    public const ERROR_RATE_LIMITED = -32029;
}
