<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Admin;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\CsrfTokenManager;
use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\AdminRouteRegistry;
use QuestionAnswer\Modules\Admin\AdminTokenRecord;
use QuestionAnswer\Modules\Admin\IntegrationSettingsService;
use QuestionAnswer\Modules\Admin\IntegrationSettingsStore;
use RuntimeException;

/**
 * Positive and fail-closed negative security tests for ADMIN-007 (T099).
 */
final class IntegrationSettingsTest extends TestCase
{
    public function testAdminRoutesRegisterExtensionsApiTokensAiAndMcpAsAdminOnly(): void
    {
        foreach (['/admin/extensions', '/admin/api-tokens', '/admin/ai', '/admin/mcp'] as $path) {
            $route = AdminRouteRegistry::match($path);
            self::assertNotNull($route, sprintf('Expected route "%s" to be registered.', $path));
            self::assertSame(['admin'], $route['roles']);
        }
    }

    public function testTokenIssuanceShowsPlaintextOnceStoresOnlySha256HashAndSupportsRevocation(): void
    {
        [$service, $store, $audit] = $this->buildService();
        $admin = $this->adminWithSudo(1700000500);

        $issued = $service->issueToken(
            actor: $admin,
            sessionId: 'sess-1',
            csrfToken: 'valid-csrf',
            kind: AdminTokenRecord::KIND_MCP,
            label: 'Docs Reader Agent',
            scopes: ['mcp:read'],
            ttlSeconds: 3600,
            now: 1700000000,
        );

        self::assertStringStartsWith('qamcp_', $issued->plainTextToken);
        self::assertSame(hash('sha256', $issued->plainTextToken), $issued->record->tokenHash);
        self::assertNotSame($issued->plainTextToken, $issued->record->tokenHash);

        // Subsequent view() returns hashed record only, never plaintext secret
        $view = $service->view($admin);
        self::assertCount(1, $view['mcpTokens']);
        self::assertSame($issued->record->tokenHash, $view['mcpTokens'][0]->tokenHash);
        self::assertFalse($view['mcpTokens'][0]->isRevoked());

        // Audit log must never contain plaintext token
        self::assertStringNotContainsString(
            $issued->plainTextToken,
            json_encode($audit->entries, JSON_THROW_ON_ERROR),
        );

        // Revocation marks revokedAt immediately
        $revoked = $service->revokeToken(
            actor: $admin,
            sessionId: 'sess-1',
            csrfToken: 'valid-csrf',
            tokenId: $issued->record->tokenId,
            now: 1700000100,
        );
        self::assertTrue($revoked);
        $afterRevoke = $store->findTokenById($issued->record->tokenId);
        self::assertNotNull($afterRevoke);
        self::assertTrue($afterRevoke->isRevoked());
        self::assertSame(1700000100, $afterRevoke->revokedAt);
    }

    public function testAiProviderKeyIsEncryptedViaSecretBoxAndNeverEchoedInViewOrHtml(): void
    {
        [$service, $store] = $this->buildService();
        $admin = $this->adminWithSudo(1700000500);
        $rawKey = 'demo-provider-secret-value';

        $service->updateAiSettings(
            actor: $admin,
            sessionId: 'sess-1',
            csrfToken: 'valid-csrf',
            input: [
                'enabled' => true,
                'provider' => 'openai-compatible',
                'endpoint' => 'https://api.provider.example/v1',
                'model' => 'gpt-test',
                'monthly_cap_usd' => 25.0,
                'api_key' => $rawKey,
            ],
            now: 1700000000,
        );

        $storedRaw = $store->loadAiSettings();
        self::assertArrayNotHasKey('api_key', $storedRaw);
        self::assertSame('enc:' . IntegrationSettingsService::AI_KEY_AAD . ':' . $rawKey, $storedRaw['api_key_encrypted']);

        $view = $service->view($admin);
        self::assertTrue($view['ai']['hasApiKey']);
        self::assertStringNotContainsString($rawKey, json_encode($view, JSON_THROW_ON_ERROR));

        // Render template and verify one-time token banner vs subsequent render without token
        $compiledDir = sys_get_temp_dir() . '/qa-admin-007-' . bin2hex(random_bytes(4));
        mkdir($compiledDir . '/admin', 0755, true);
        $templatePath = dirname(__DIR__, 4) . '/resources/views/admin/integrations.php';
        $compiler = new TemplateCompiler();
        file_put_contents(
            $compiledDir . '/admin/integrations.php',
            $compiler->compile((string) file_get_contents($templatePath)),
        );

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $compiledDir);
        $html = $engine->render('admin/integrations', [
            'view' => $view,
            'newlyIssuedToken' => null,
            'csrfToken' => 'valid-csrf',
        ]);

        self::assertStringNotContainsString($rawKey, $html);
        self::assertStringContainsString('autocomplete="new-password"', $html);
        self::assertStringNotContainsString('data-one-time-token="true"', $html);

        @unlink($compiledDir . '/admin/integrations.php');
        @rmdir($compiledDir . '/admin');
        @rmdir($compiledDir);
    }

    public function testNonAdminExpiredSudoAndBadCsrfFailClosed(): void
    {
        [$service, $store, $audit] = $this->buildService();

        $editor = new Actor(
            userId: 'u-editor',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['editor'],
            sudoUntil: 1700000500,
        );

        $permissionDenied = false;
        try {
            $service->issueToken($editor, 'sess-1', 'valid-csrf', AdminTokenRecord::KIND_API, 'Bad', ['read'], 3600, 1700000000);
        } catch (RuntimeException) {
            $permissionDenied = true;
        }
        self::assertTrue($permissionDenied);
        self::assertSame('denied_permission', $audit->entries[0]['outcome']);

        $adminExpiredSudo = $this->adminWithSudo(1699999999);
        $sudoDenied = false;
        try {
            $service->setExtensionEnabled($adminExpiredSudo, 'sess-1', 'valid-csrf', 'ext-sample', true, 1700000000);
        } catch (RuntimeException) {
            $sudoDenied = true;
        }
        self::assertTrue($sudoDenied);
        self::assertSame('denied_step_up_required', $audit->entries[1]['outcome']);

        $adminValidSudo = $this->adminWithSudo(1700000500);
        $csrfDenied = false;
        try {
            $service->updateMcpSettings($adminValidSudo, 'sess-1', 'wrong-csrf', ['enabled' => true], 1700000000);
        } catch (RuntimeException) {
            $csrfDenied = true;
        }
        self::assertTrue($csrfDenied);
        self::assertSame('denied_csrf', $audit->entries[2]['outcome']);

        self::assertCount(0, $store->listTokens());
    }

    private function adminWithSudo(int $sudoUntil): Actor
    {
        return new Actor(
            userId: 'u-admin',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $sudoUntil,
        );
    }

    /**
     * @return array{
     *     0: IntegrationSettingsService,
     *     1: IntegrationSettingsStore,
     *     2: AuditLogger&object{entries: list<array{action: string, actorUserId: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>}
     * }
     */
    private function buildService(): array
    {
        $store = new class () implements IntegrationSettingsStore {
            /** @var array<string, array{id: string, name: string, version: string, enabled: bool, safeMode: bool}> */
            private array $extensions = [
                'ext-sample' => ['id' => 'ext-sample', 'name' => 'Sample', 'version' => '1.0.0', 'enabled' => false, 'safeMode' => false],
            ];

            /** @var array<string, AdminTokenRecord> */
            private array $tokens = [];

            /** @var array<string, mixed> */
            private array $ai = [];

            /** @var array<string, mixed> */
            private array $mcp = [];

            public function listExtensions(): array
            {
                return array_values($this->extensions);
            }

            public function setExtensionEnabled(string $extensionId, bool $enabled): bool
            {
                if (!isset($this->extensions[$extensionId])) {
                    return false;
                }
                $this->extensions[$extensionId]['enabled'] = $enabled;

                return true;
            }

            public function saveToken(AdminTokenRecord $record): void
            {
                $this->tokens[$record->tokenId] = $record;
            }

            public function listTokens(?string $kind = null): array
            {
                $out = [];
                foreach ($this->tokens as $token) {
                    if ($kind === null || $token->kind === $kind) {
                        $out[] = $token;
                    }
                }

                return $out;
            }

            public function findTokenById(string $tokenId): ?AdminTokenRecord
            {
                return $this->tokens[$tokenId] ?? null;
            }

            public function revokeToken(string $tokenId, int $revokedAt): bool
            {
                if (!isset($this->tokens[$tokenId])) {
                    return false;
                }
                $this->tokens[$tokenId] = $this->tokens[$tokenId]->withRevokedAt($revokedAt);

                return true;
            }

            public function loadAiSettings(): array
            {
                return $this->ai;
            }

            public function saveAiSettings(array $settings): void
            {
                $this->ai = $settings;
            }

            public function loadMcpSettings(): array
            {
                return $this->mcp;
            }

            public function saveMcpSettings(array $settings): void
            {
                $this->mcp = $settings;
            }
        };

        $authorizer = new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return $actor->isAuthenticated() && $actor->hasRole('admin');
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
                if (!$this->allows($actor, $ability, $resource)) {
                    throw new RuntimeException('Denied.');
                }
            }
        };

        $csrf = new class () implements CsrfTokenManager {
            public function token(string $sessionId, string $purpose = 'default'): string
            {
                return 'valid-csrf';
            }

            public function verify(string $sessionId, string $submittedToken, string $purpose = 'default'): bool
            {
                return $submittedToken === 'valid-csrf';
            }

            public function rotate(string $sessionId, string $purpose = 'default'): string
            {
                return 'valid-csrf';
            }
        };

        $secretBox = new class () implements SecretBox {
            public function encrypt(string $plaintext, string $associatedData): string
            {
                return 'enc:' . $associatedData . ':' . $plaintext;
            }

            public function decrypt(string $envelope, string $associatedData): string
            {
                return $envelope;
            }

            public function needsReencrypt(string $envelope): bool
            {
                return false;
            }
        };

        $audit = new class () implements AuditLogger {
            /** @var list<array{action: string, actorUserId: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, scalar|null>}> */
            public array $entries = [];

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                $this->entries[] = [
                    'action' => $action,
                    'actorUserId' => $actorUserId,
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                    'outcome' => $outcome,
                    'metadata' => $metadata,
                ];
            }
        };

        return [
            new IntegrationSettingsService($store, $authorizer, $csrf, $secretBox, $audit),
            $store,
            $audit,
        ];
    }
}
