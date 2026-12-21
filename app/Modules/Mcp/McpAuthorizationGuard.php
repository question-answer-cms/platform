<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Enforces MCP bearer token validation, scope checks, object-level Authorizer checks,
 * and append-only AuditLogger recording for every tool/resource call (MCP-003, SEC-E-04).
 */
final class McpAuthorizationGuard
{
    public const SCOPE_READ = 'mcp:read';
    public const SCOPE_WRITE_DRAFTS = 'mcp:write:drafts';

    public const AUDIT_ACTION = 'mcp.tool_call';

    public function __construct(
        private readonly McpTokenService $tokenService,
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * Authenticate token (when present or required), check scope and object-level Authorizer,
     * and record an audit event with token ID, tool name, and outcome.
     *
     * @throws McpRpcException On invalid/expired/revoked/missing token (401) or out-of-scope/unauthorized (403).
     */
    public function authorizeAndAudit(
        Request $request,
        string $toolName,
        string $requiredScope,
        string $ability,
        object|string $resource,
        string $targetType = 'mcp_resource',
        string $targetId = '*',
        bool $requireToken = true,
        ?int $now = null,
    ): McpAuthorizedContext {
        $bearer = $this->extractBearerToken($request);

        if ($bearer === null) {
            if ($requireToken) {
                $this->recordAudit(
                    actorUserId: null,
                    tokenId: null,
                    toolName: $toolName,
                    targetType: $targetType,
                    targetId: $targetId,
                    outcome: 'denied_missing_token',
                    extra: ['required_scope' => $requiredScope],
                );

                throw new McpRpcException(
                    McpProtocol::ERROR_UNAUTHORIZED,
                    'Missing Bearer token for MCP tool call.',
                    401,
                    ['WWW-Authenticate' => 'Bearer realm="mcp"'],
                );
            }

            $actor = Actor::anonymous();
            $tokenId = null;
            $scopes = [];
        } else {
            $auth = $this->tokenService->authenticate($bearer, $now);

            if (!$auth->isValid() || $auth->record === null || $auth->actor === null) {
                $tokenId = $auth->record?->tokenId;
                $actorUserId = $auth->record?->userId;
                $outcome = match ($auth->status) {
                    McpTokenAuthenticationResult::STATUS_EXPIRED => 'denied_expired_token',
                    McpTokenAuthenticationResult::STATUS_REVOKED => 'denied_revoked_token',
                    default => 'denied_invalid_token',
                };
                $message = match ($auth->status) {
                    McpTokenAuthenticationResult::STATUS_EXPIRED => 'MCP bearer token has expired.',
                    McpTokenAuthenticationResult::STATUS_REVOKED => 'MCP bearer token has been revoked.',
                    default => 'Invalid MCP bearer token.',
                };

                $this->recordAudit(
                    actorUserId: $actorUserId,
                    tokenId: $tokenId,
                    toolName: $toolName,
                    targetType: $targetType,
                    targetId: $targetId,
                    outcome: $outcome,
                    extra: ['required_scope' => $requiredScope],
                );

                throw new McpRpcException(
                    McpProtocol::ERROR_UNAUTHORIZED,
                    $message,
                    401,
                    ['WWW-Authenticate' => 'Bearer realm="mcp", error="invalid_token"'],
                );
            }

            $record = $auth->record;
            $actor = $auth->actor;
            $tokenId = $record->tokenId;
            $scopes = $record->scopes;

            if (!$record->hasScope($requiredScope)) {
                $this->recordAudit(
                    actorUserId: $actor->userId,
                    tokenId: $tokenId,
                    toolName: $toolName,
                    targetType: $targetType,
                    targetId: $targetId,
                    outcome: 'denied_out_of_scope',
                    extra: ['required_scope' => $requiredScope],
                );

                throw new McpRpcException(
                    McpProtocol::ERROR_FORBIDDEN,
                    sprintf('MCP token lacks required scope "%s".', $requiredScope),
                    403,
                );
            }
        }

        if (!$this->authorizer->allows($actor, $ability, $resource)) {
            $this->recordAudit(
                actorUserId: $actor->userId,
                tokenId: $tokenId,
                toolName: $toolName,
                targetType: $targetType,
                targetId: $targetId,
                outcome: 'denied_unauthorized',
                extra: ['ability' => $ability, 'required_scope' => $requiredScope],
            );

            throw new McpRpcException(
                McpProtocol::ERROR_FORBIDDEN,
                sprintf('Actor is not authorized to invoke "%s".', $toolName),
                403,
            );
        }

        $this->recordAudit(
            actorUserId: $actor->userId,
            tokenId: $tokenId,
            toolName: $toolName,
            targetType: $targetType,
            targetId: $targetId,
            outcome: 'allowed',
            extra: ['ability' => $ability, 'required_scope' => $requiredScope],
        );

        return new McpAuthorizedContext(
            actor: $actor,
            tokenId: $tokenId,
            scopes: $scopes,
        );
    }

    private function extractBearerToken(Request $request): ?string
    {
        $header = $request->header('authorization');

        if ($header === null) {
            return null;
        }

        $trimmed = trim($header);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', $trimmed, $matches) !== 1) {
            return '';
        }

        return trim($matches[1]);
    }

    /**
     * @param array<string, scalar|null> $extra
     */
    private function recordAudit(
        ?string $actorUserId,
        ?string $tokenId,
        string $toolName,
        string $targetType,
        string $targetId,
        string $outcome,
        array $extra = [],
    ): void {
        $metadata = array_merge(
            [
                'token_id' => $tokenId,
                'tool' => $toolName,
                'outcome' => $outcome,
            ],
            $extra,
        );

        $this->auditLogger->record(
            action: self::AUDIT_ACTION,
            actorUserId: $actorUserId,
            targetType: $targetType,
            targetId: $targetId,
            outcome: $outcome,
            metadata: $metadata,
        );
    }
}
