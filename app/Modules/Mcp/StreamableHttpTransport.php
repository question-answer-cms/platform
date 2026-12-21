<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use JsonException;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Request-scoped Streamable HTTP transport for MCP 2025-03-26 (ADR 0008, MCP-001).
 *
 * Runs strictly within a single synchronous PHP HTTP request with zero persistent
 * background process or long-lived SSE stream, enforcing Origin validation, JSON-RPC 2.0
 * framing, protocol version negotiation, and capability advertisement.
 */
final class StreamableHttpTransport
{
    public const MAX_BODY_BYTES = 1048576;

    /**
     * @var array<string, McpMethodHandler>
     */
    private array $handlers = [];

    /**
     * @param list<string> $allowedOrigins Allowed Origin header values (DNS-rebinding defense).
     */
    public function __construct(
        private readonly McpServerInfo $serverInfo = new McpServerInfo(),
        private readonly array $allowedOrigins = [],
    ) {
    }

    public function registerHandler(string $method, McpMethodHandler $handler): void
    {
        $this->handlers[$method] = $handler;
    }

    public function handle(Request $request): Response
    {
        if (strtoupper($request->method) !== 'POST') {
            return new Response(
                status: 405,
                body: json_encode(
                    ['error' => 'Method Not Allowed. Use POST with application/json for MCP Streamable HTTP.'],
                    JSON_THROW_ON_ERROR,
                ),
                headers: [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Allow' => 'POST',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        $origin = $request->header('origin');

        if ($origin !== null && trim($origin) !== '' && !$this->isAllowedOrigin($origin, $request)) {
            return new Response(
                status: 403,
                body: json_encode(['error' => 'Untrusted Origin header.'], JSON_THROW_ON_ERROR),
                headers: [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        if (strlen($request->body) > self::MAX_BODY_BYTES) {
            return new Response(
                status: 413,
                body: json_encode(['error' => 'MCP request body exceeds maximum size.'], JSON_THROW_ON_ERROR),
                headers: [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        $contentType = strtolower(trim($request->header('content-type') ?? ''));

        if (!str_starts_with($contentType, 'application/json')) {
            return new Response(
                status: 415,
                body: json_encode(['error' => 'Content-Type must be application/json.'], JSON_THROW_ON_ERROR),
                headers: [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        $headerVersion = $request->header(strtolower(McpProtocol::HEADER_PROTOCOL_VERSION));

        if (
            $headerVersion !== null
            && trim($headerVersion) !== ''
            && !in_array(trim($headerVersion), McpProtocol::SUPPORTED_VERSIONS, true)
        ) {
            return $this->jsonRpcError(
                null,
                McpProtocol::ERROR_INVALID_REQUEST,
                sprintf('Unsupported %s "%s". Supported: %s.', McpProtocol::HEADER_PROTOCOL_VERSION, trim($headerVersion), McpProtocol::SPEC_VERSION),
                400,
            );
        }

        try {
            $decoded = json_decode($request->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->jsonRpcError(null, McpProtocol::ERROR_PARSE, 'Malformed JSON payload.', 400);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return $this->jsonRpcError(null, McpProtocol::ERROR_INVALID_REQUEST, 'JSON-RPC message must be an object.', 400);
        }

        if (($decoded['jsonrpc'] ?? null) !== McpProtocol::JSONRPC_VERSION) {
            return $this->jsonRpcError(null, McpProtocol::ERROR_INVALID_REQUEST, 'Field "jsonrpc" must equal "2.0".', 400);
        }

        $method = $decoded['method'] ?? null;

        if (!is_string($method) || trim($method) === '') {
            return $this->jsonRpcError(null, McpProtocol::ERROR_INVALID_REQUEST, 'Field "method" must be a non-empty string.', 400);
        }

        $hasId = array_key_exists('id', $decoded);
        $rawId = $decoded['id'] ?? null;

        if ($hasId && !is_int($rawId) && !is_string($rawId) && $rawId !== null) {
            return $this->jsonRpcError(null, McpProtocol::ERROR_INVALID_REQUEST, 'Field "id" must be a string, integer, or null.', 400);
        }

        $params = $decoded['params'] ?? [];

        if (!is_array($params) || (count($params) > 0 && array_is_list($params))) {
            return $this->jsonRpcError($rawId, McpProtocol::ERROR_INVALID_PARAMS, 'Field "params" must be an object.', 400);
        }

        /** @var array<string, mixed> $params */
        $rpc = new McpJsonRpcRequest($method, $rawId, $params, $hasId);

        if ($rpc->method === 'initialize') {
            return $this->handleInitialize($rpc);
        }

        if ($rpc->method === 'notifications/initialized') {
            return new Response(
                status: 202,
                body: '',
                headers: [
                    McpProtocol::HEADER_PROTOCOL_VERSION => McpProtocol::SPEC_VERSION,
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        if ($rpc->method === 'ping') {
            return $this->jsonRpcResult($rpc->id, []);
        }

        if (isset($this->handlers[$rpc->method])) {
            try {
                $result = $this->handlers[$rpc->method]->handle($rpc, $request);
            } catch (McpRpcException $exception) {
                return $this->jsonRpcError(
                    $rpc->id,
                    $exception->rpcCode,
                    $exception->getMessage(),
                    $exception->httpStatus,
                    $exception->headers,
                );
            }

            if ($rpc->isNotification()) {
                return new Response(
                    status: 202,
                    body: '',
                    headers: [
                        McpProtocol::HEADER_PROTOCOL_VERSION => McpProtocol::SPEC_VERSION,
                        'Cache-Control' => 'no-store, private',
                        'X-Content-Type-Options' => 'nosniff',
                    ],
                );
            }

            return $this->jsonRpcResult($rpc->id, $result);
        }

        return $this->jsonRpcError(
            $rpc->id,
            McpProtocol::ERROR_METHOD_NOT_FOUND,
            sprintf('Method "%s" not found.', $rpc->method),
            200,
        );
    }

    private function handleInitialize(McpJsonRpcRequest $rpc): Response
    {
        $clientVersion = $rpc->params['protocolVersion'] ?? null;

        if (!is_string($clientVersion) || !in_array($clientVersion, McpProtocol::SUPPORTED_VERSIONS, true)) {
            return $this->jsonRpcError(
                $rpc->id,
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf(
                    'Unsupported MCP protocolVersion. This server pins specification version "%s".',
                    McpProtocol::SPEC_VERSION,
                ),
                200,
            );
        }

        $clientInfo = $rpc->params['clientInfo'] ?? null;

        if (!is_array($clientInfo) || !is_string($clientInfo['name'] ?? null) || trim($clientInfo['name']) === '') {
            return $this->jsonRpcError(
                $rpc->id,
                McpProtocol::ERROR_INVALID_PARAMS,
                'Initialize requires clientInfo with a non-empty string name.',
                200,
            );
        }

        $result = [
            'protocolVersion' => McpProtocol::SPEC_VERSION,
            'capabilities' => $this->serverInfo->capabilities(),
            'serverInfo' => [
                'name' => $this->serverInfo->name,
                'version' => $this->serverInfo->version,
            ],
        ];

        if ($this->serverInfo->instructions !== null && $this->serverInfo->instructions !== '') {
            $result['instructions'] = $this->serverInfo->instructions;
        }

        return $this->jsonRpcResult($rpc->id, $result);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function jsonRpcResult(int|string|null $id, array $result): Response
    {
        $payload = [
            'jsonrpc' => McpProtocol::JSONRPC_VERSION,
            'id' => $id,
            'result' => $result === [] ? (object) [] : $result,
        ];

        return new Response(
            status: 200,
            body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: [
                'Content-Type' => 'application/json; charset=utf-8',
                McpProtocol::HEADER_PROTOCOL_VERSION => McpProtocol::SPEC_VERSION,
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    private function jsonRpcError(
        int|string|null $id,
        int $code,
        string $message,
        int $httpStatus,
        array $extraHeaders = [],
    ): Response {
        $payload = [
            'jsonrpc' => McpProtocol::JSONRPC_VERSION,
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];

        $headers = array_merge(
            [
                'Content-Type' => 'application/json; charset=utf-8',
                McpProtocol::HEADER_PROTOCOL_VERSION => McpProtocol::SPEC_VERSION,
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
            $extraHeaders,
        );

        return new Response(
            status: $httpStatus,
            body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: $headers,
        );
    }

    private function isAllowedOrigin(string $origin, Request $request): bool
    {
        $sameOrigin = $request->scheme . '://' . $request->host;

        if ($origin === $sameOrigin) {
            return true;
        }

        return in_array($origin, $this->allowedOrigins, true);
    }
}
