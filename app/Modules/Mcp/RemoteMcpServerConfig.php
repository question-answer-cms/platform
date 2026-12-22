<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use InvalidArgumentException;

/**
 * Immutable administrator-configured remote MCP server entry (MCP-005, SEC-E-05).
 */
final readonly class RemoteMcpServerConfig
{
    public const MAX_TIMEOUT_SECONDS = 30;
    public const MAX_RESPONSE_BYTES = 1048576;

    /**
     * @param list<string> $allowedTools Explicit tool allow-list (empty allows any tool on this server).
     */
    public function __construct(
        public string $serverId,
        public string $endpointUrl,
        public bool $enabled = false,
        public array $allowedTools = [],
        public int $timeoutSeconds = 10,
        public int $maxResponseBytes = 262144,
        public ?string $authorizationHeader = null,
    ) {
        if (trim($serverId) === '') {
            throw new InvalidArgumentException('Remote MCP serverId must be non-empty.');
        }

        if (trim($endpointUrl) === '') {
            throw new InvalidArgumentException('Remote MCP endpointUrl must be non-empty.');
        }

        if ($timeoutSeconds < 1 || $timeoutSeconds > self::MAX_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException(
                sprintf('Remote MCP timeoutSeconds must be between 1 and %d.', self::MAX_TIMEOUT_SECONDS),
            );
        }

        if ($maxResponseBytes < 1024 || $maxResponseBytes > self::MAX_RESPONSE_BYTES) {
            throw new InvalidArgumentException(
                sprintf('Remote MCP maxResponseBytes must be between 1024 and %d.', self::MAX_RESPONSE_BYTES),
            );
        }
    }

    public function allowsTool(string $toolName): bool
    {
        if ($this->allowedTools === []) {
            return true;
        }

        return in_array($toolName, $this->allowedTools, true);
    }
}
