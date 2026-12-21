<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Auth\Actor;

/**
 * Immutable outcome of authenticating an MCP bearer token (MCP-003).
 */
final readonly class McpTokenAuthenticationResult
{
    public const STATUS_VALID = 'valid';
    public const STATUS_INVALID = 'invalid';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REVOKED = 'revoked';

    public function __construct(
        public string $status,
        public ?McpTokenRecord $record = null,
        public ?Actor $actor = null,
    ) {
    }

    public function isValid(): bool
    {
        return $this->status === self::STATUS_VALID && $this->record !== null && $this->actor !== null;
    }
}
