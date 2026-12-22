<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Auth\Actor;

/**
 * Explicit actor approval token required before any local write derived from remote MCP output (MCP-005, SEC-E-05).
 */
final readonly class ExplicitLocalWriteApproval
{
    public function __construct(
        public Actor $actor,
        public string $remoteServerId,
        public string $approvedPayloadSha256,
        public string $actionName,
        public bool $explicitlyApproved,
    ) {
    }
}
