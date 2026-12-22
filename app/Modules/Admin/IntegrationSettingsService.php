<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\CsrfTokenManager;
use QuestionAnswer\Contracts\Security\SecretBox;
use RuntimeException;

/**
 * Admin settings service for extensions, API tokens, AI providers, and MCP access (ADMIN-007).
 *
 * Reuses Authorizer permissions, step-up sudo verification (Actor::hasValidSudo),
 * CsrfTokenManager verification, SecretBox encryption for write-only AI provider keys,
 * and AuditLogger recording. Issued API and MCP tokens are shown in plaintext strictly
 * once and stored exclusively as SHA-256 hashes.
 */
final class IntegrationSettingsService
{
    public const CSRF_PURPOSE = 'admin.integrations';
    public const AI_KEY_AAD = 'admin:ai_provider_key';

    public const MAX_TTL_SECONDS = 31536000;
    private const SCOPE_PATTERN = '/^[a-z0-9][a-z0-9:._-]{1,63}$/';

    public function __construct(
        private readonly IntegrationSettingsStore $store,
        private readonly Authorizer $authorizer,
        private readonly CsrfTokenManager $csrf,
        private readonly SecretBox $secretBox,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Load sanitized read view for all four integration settings pages.
     *
     * Never exposes stored AI provider keys or plaintext tokens.
     *
     * @return array{
     *     extensions: list<array{id: string, name: string, version: string, enabled: bool, safeMode: bool}>,
     *     apiTokens: list<AdminTokenRecord>,
     *     mcpTokens: list<AdminTokenRecord>,
     *     ai: array{enabled: bool, provider: string, endpoint: string, model: string, monthlyCapUsd: float, hasApiKey: bool},
     *     mcp: array{enabled: bool, allowAnonymousRead: bool, allowOutboundClient: bool, rateLimitPerMinute: int}
     * }
     */
    public function view(Actor $actor): array
    {
        $this->assertAdminPermission($actor, 'admin.settings.manage', 'integrations', 'admin.integrations.view');

        $aiRaw = $this->store->loadAiSettings();
        $mcpRaw = $this->store->loadMcpSettings();

        return [
            'extensions' => $this->store->listExtensions(),
            'apiTokens' => $this->store->listTokens(AdminTokenRecord::KIND_API),
            'mcpTokens' => $this->store->listTokens(AdminTokenRecord::KIND_MCP),
            'ai' => [
                'enabled' => (bool) ($aiRaw['enabled'] ?? false),
                'provider' => is_string($aiRaw['provider'] ?? null) ? $aiRaw['provider'] : 'none',
                'endpoint' => is_string($aiRaw['endpoint'] ?? null) ? $aiRaw['endpoint'] : '',
                'model' => is_string($aiRaw['model'] ?? null) ? $aiRaw['model'] : '',
                'monthlyCapUsd' => is_numeric($aiRaw['monthly_cap_usd'] ?? null) ? (float) $aiRaw['monthly_cap_usd'] : 0.0,
                'hasApiKey' => is_string($aiRaw['api_key_encrypted'] ?? null) && $aiRaw['api_key_encrypted'] !== '',
            ],
            'mcp' => [
                'enabled' => (bool) ($mcpRaw['enabled'] ?? false),
                'allowAnonymousRead' => (bool) ($mcpRaw['allow_anonymous_read'] ?? false),
                'allowOutboundClient' => (bool) ($mcpRaw['allow_outbound_client'] ?? false),
                'rateLimitPerMinute' => is_int($mcpRaw['rate_limit_per_minute'] ?? null) ? $mcpRaw['rate_limit_per_minute'] : 30,
            ],
        ];
    }

    public function setExtensionEnabled(
        Actor $actor,
        string $sessionId,
        string $csrfToken,
        string $extensionId,
        bool $enabled,
        ?int $now = null,
    ): bool {
        $this->assertSensitiveMutation(
            actor: $actor,
            sessionId: $sessionId,
            csrfToken: $csrfToken,
            ability: 'admin.extensions.manage',
            targetType: 'extension',
            targetId: $extensionId,
            auditAction: 'admin.extensions.toggle',
            now: $now,
        );

        $trimmedId = trim($extensionId);
        if ($trimmedId === '') {
            throw new InvalidArgumentException('Extension ID must be non-empty.');
        }

        $updated = $this->store->setExtensionEnabled($trimmedId, $enabled);

        $this->audit->record(
            action: 'admin.extensions.toggle',
            actorUserId: $actor->userId,
            targetType: 'extension',
            targetId: $trimmedId,
            outcome: $updated ? 'success' : 'not_found',
            metadata: ['enabled' => $enabled],
        );

        return $updated;
    }

    /**
     * Issue a new API or MCP token. The plaintext token is returned strictly once and
     * only its SHA-256 hash is persisted in the store.
     *
     * @param list<string> $scopes
     */
    public function issueToken(
        Actor $actor,
        string $sessionId,
        string $csrfToken,
        string $kind,
        string $label,
        array $scopes,
        int $ttlSeconds,
        ?int $now = null,
    ): AdminIssuedToken {
        $ability = $kind === AdminTokenRecord::KIND_MCP ? 'admin.mcp.manage' : 'admin.tokens.manage';
        $this->assertSensitiveMutation(
            actor: $actor,
            sessionId: $sessionId,
            csrfToken: $csrfToken,
            ability: $ability,
            targetType: 'token',
            targetId: $kind,
            auditAction: 'admin.token.issue',
            now: $now,
        );

        if ($kind !== AdminTokenRecord::KIND_API && $kind !== AdminTokenRecord::KIND_MCP) {
            throw new InvalidArgumentException(sprintf('Unsupported token kind "%s".', $kind));
        }

        $trimmedLabel = trim($label);
        if ($trimmedLabel === '' || strlen($trimmedLabel) > 100) {
            throw new InvalidArgumentException('Token label must be between 1 and 100 characters.');
        }

        if ($scopes === []) {
            throw new InvalidArgumentException('At least one token scope is required.');
        }

        $normalizedScopes = [];
        foreach ($scopes as $scope) {
            $trimmedScope = trim($scope);
            if ($trimmedScope === '' || preg_match(self::SCOPE_PATTERN, $trimmedScope) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid token scope "%s".', $scope));
            }
            if (!in_array($trimmedScope, $normalizedScopes, true)) {
                $normalizedScopes[] = $trimmedScope;
            }
        }

        if ($ttlSeconds < 60 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException(
                sprintf('Token TTL must be between 60 and %d seconds.', self::MAX_TTL_SECONDS),
            );
        }

        $issuedAt = $now ?? time();
        $prefix = $kind === AdminTokenRecord::KIND_MCP ? 'qamcp_' : 'qaapi_';
        $plainText = $prefix . bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainText);
        $tokenId = $kind . 'tok_' . bin2hex(random_bytes(12));

        $record = new AdminTokenRecord(
            tokenId: $tokenId,
            kind: $kind,
            label: $trimmedLabel,
            userId: (string) $actor->userId,
            tokenHash: $tokenHash,
            scopes: $normalizedScopes,
            createdAt: $issuedAt,
            expiresAt: $issuedAt + $ttlSeconds,
            revokedAt: null,
        );

        $this->store->saveToken($record);

        $this->audit->record(
            action: 'admin.token.issue',
            actorUserId: $actor->userId,
            targetType: 'token',
            targetId: $tokenId,
            outcome: 'success',
            metadata: [
                'kind' => $kind,
                'scopes' => implode(',', $normalizedScopes),
            ],
        );

        return new AdminIssuedToken($record, $plainText);
    }

    public function revokeToken(
        Actor $actor,
        string $sessionId,
        string $csrfToken,
        string $tokenId,
        ?int $now = null,
    ): bool {
        $existing = $this->store->findTokenById($tokenId);
        $ability = ($existing !== null && $existing->kind === AdminTokenRecord::KIND_MCP)
            ? 'admin.mcp.manage'
            : 'admin.tokens.manage';

        $this->assertSensitiveMutation(
            actor: $actor,
            sessionId: $sessionId,
            csrfToken: $csrfToken,
            ability: $ability,
            targetType: 'token',
            targetId: $tokenId,
            auditAction: 'admin.token.revoke',
            now: $now,
        );

        $revoked = $this->store->revokeToken($tokenId, $now ?? time());

        $this->audit->record(
            action: 'admin.token.revoke',
            actorUserId: $actor->userId,
            targetType: 'token',
            targetId: $tokenId,
            outcome: $revoked ? 'success' : 'not_found',
        );

        return $revoked;
    }

    /**
     * Update AI provider settings; any submitted API key is encrypted through SecretBox
     * and never persisted or returned in plaintext.
     *
     * @param array<string, mixed> $input
     */
    public function updateAiSettings(
        Actor $actor,
        string $sessionId,
        string $csrfToken,
        array $input,
        ?int $now = null,
    ): void {
        $this->assertSensitiveMutation(
            actor: $actor,
            sessionId: $sessionId,
            csrfToken: $csrfToken,
            ability: 'admin.ai.manage',
            targetType: 'ai_settings',
            targetId: 'provider',
            auditAction: 'admin.ai.update',
            now: $now,
        );

        $current = $this->store->loadAiSettings();
        $next = $current;

        if (array_key_exists('enabled', $input)) {
            $next['enabled'] = (bool) $input['enabled'];
        }

        if (array_key_exists('provider', $input)) {
            if (!is_string($input['provider'])) {
                throw new InvalidArgumentException('AI provider must be a string.');
            }
            $next['provider'] = trim($input['provider']);
        }

        if (array_key_exists('endpoint', $input)) {
            if (!is_string($input['endpoint'])) {
                throw new InvalidArgumentException('AI endpoint must be a string.');
            }
            $endpoint = trim($input['endpoint']);
            if ($endpoint !== '' && !str_starts_with(strtolower($endpoint), 'https://')) {
                throw new InvalidArgumentException('AI provider endpoint must use https.');
            }
            $next['endpoint'] = $endpoint;
        }

        if (array_key_exists('model', $input)) {
            if (!is_string($input['model'])) {
                throw new InvalidArgumentException('AI model must be a string.');
            }
            $next['model'] = trim($input['model']);
        }

        if (array_key_exists('monthly_cap_usd', $input)) {
            if (!is_numeric($input['monthly_cap_usd']) || (float) $input['monthly_cap_usd'] < 0.0) {
                throw new InvalidArgumentException('AI monthly_cap_usd must be a non-negative number.');
            }
            $next['monthly_cap_usd'] = (float) $input['monthly_cap_usd'];
        }

        if (isset($input['clear_api_key']) && $input['clear_api_key'] === true) {
            $next['api_key_encrypted'] = null;
        } elseif (array_key_exists('api_key', $input) && is_string($input['api_key']) && trim($input['api_key']) !== '') {
            $next['api_key_encrypted'] = $this->secretBox->encrypt(trim($input['api_key']), self::AI_KEY_AAD);
        }

        unset($next['api_key']);
        $this->store->saveAiSettings($next);

        $this->audit->record(
            action: 'admin.ai.update',
            actorUserId: $actor->userId,
            targetType: 'ai_settings',
            targetId: 'provider',
            outcome: 'success',
            metadata: ['enabled' => (bool) ($next['enabled'] ?? false)],
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function updateMcpSettings(
        Actor $actor,
        string $sessionId,
        string $csrfToken,
        array $input,
        ?int $now = null,
    ): void {
        $this->assertSensitiveMutation(
            actor: $actor,
            sessionId: $sessionId,
            csrfToken: $csrfToken,
            ability: 'admin.mcp.manage',
            targetType: 'mcp_settings',
            targetId: 'access',
            auditAction: 'admin.mcp.update',
            now: $now,
        );

        $current = $this->store->loadMcpSettings();
        $next = $current;

        if (array_key_exists('enabled', $input)) {
            $next['enabled'] = (bool) $input['enabled'];
        }

        if (array_key_exists('allow_anonymous_read', $input)) {
            $next['allow_anonymous_read'] = (bool) $input['allow_anonymous_read'];
        }

        if (array_key_exists('allow_outbound_client', $input)) {
            $next['allow_outbound_client'] = (bool) $input['allow_outbound_client'];
        }

        if (array_key_exists('rate_limit_per_minute', $input)) {
            if (!is_int($input['rate_limit_per_minute']) || $input['rate_limit_per_minute'] < 1 || $input['rate_limit_per_minute'] > 600) {
                throw new InvalidArgumentException('MCP rate_limit_per_minute must be an integer between 1 and 600.');
            }
            $next['rate_limit_per_minute'] = $input['rate_limit_per_minute'];
        }

        $this->store->saveMcpSettings($next);

        $this->audit->record(
            action: 'admin.mcp.update',
            actorUserId: $actor->userId,
            targetType: 'mcp_settings',
            targetId: 'access',
            outcome: 'success',
            metadata: ['enabled' => (bool) ($next['enabled'] ?? false)],
        );
    }

    private function assertAdminPermission(
        Actor $actor,
        string $ability,
        string $targetId,
        string $auditAction,
    ): void {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
            || !$this->authorizer->allows($actor, $ability, $targetId)
        ) {
            $this->audit->record(
                action: $auditAction,
                actorUserId: $actor->userId,
                targetType: 'integrations',
                targetId: $targetId,
                outcome: 'denied_permission',
            );

            throw new RuntimeException('Administrator permission is required.');
        }
    }

    private function assertSensitiveMutation(
        Actor $actor,
        string $sessionId,
        string $csrfToken,
        string $ability,
        string $targetType,
        string $targetId,
        string $auditAction,
        ?int $now,
    ): void {
        $this->assertAdminPermission($actor, $ability, $targetId, $auditAction);

        if (!$this->csrf->verify($sessionId, $csrfToken, self::CSRF_PURPOSE)) {
            $this->audit->record(
                action: $auditAction,
                actorUserId: $actor->userId,
                targetType: $targetType,
                targetId: $targetId,
                outcome: 'denied_csrf',
            );

            throw new RuntimeException('Invalid CSRF token.');
        }

        $currentTime = $now ?? time();

        if (!$actor->hasValidSudo($currentTime)) {
            $this->audit->record(
                action: $auditAction,
                actorUserId: $actor->userId,
                targetType: $targetType,
                targetId: $targetId,
                outcome: 'denied_step_up_required',
            );

            throw new RuntimeException('Recent step-up authentication (sudo) is required for this change.');
        }
    }
}
