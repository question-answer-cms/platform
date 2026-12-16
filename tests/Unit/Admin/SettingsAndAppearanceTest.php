<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\SettingsStore;
use QuestionAnswer\Modules\Admin\SiteSettingsService;
use RuntimeException;

/**
 * Verifies ADMIN-004: validated site settings & appearance editing, write-only secrets
 * encrypted via SecretBox with immutable AAD, targeted cache invalidation, admin-only
 * RBAC enforcement, audit logging without secret leakage, and restricted-dialect template.
 */
final class SettingsAndAppearanceTest extends TestCase
{
    private string $compiledDir = '';

    /**
     * @var array<string, mixed>
     */
    private array $storeData = [];

    /**
     * @var list<array{aad: string, ciphertext: string}>
     */
    private array $encryptCalls = [];

    /**
     * @var list<list<string>>
     */
    private array $invalidatedTags = [];

    /**
     * @var list<ResourceChange>
     */
    private array $publishedChanges = [];

    /**
     * @var list<array{action: string, actor: ?string, outcome: string, metadata: array<string, scalar|null>}>
     */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->storeData = [];
        $this->encryptCalls = [];
        $this->invalidatedTags = [];
        $this->publishedChanges = [];
        $this->auditEntries = [];

        $this->compiledDir = sys_get_temp_dir() . '/qa-admin-004-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/admin', 0700, true);
    }

    protected function tearDown(): void
    {
        $compiled = $this->compiledDir . '/admin/settings.php';

        if (is_file($compiled)) {
            unlink($compiled);
        }

        if (is_dir($this->compiledDir . '/admin')) {
            rmdir($this->compiledDir . '/admin');
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function createService(): SiteSettingsService
    {
        $load = fn (): array => $this->storeData;
        $save = function (array $values): void {
            $this->storeData = $values;
        };

        $store = new class ($load, $save) implements SettingsStore {
            /**
             * @param callable(): array<string, mixed> $load
             * @param callable(array<string, mixed>): void $save
             */
            public function __construct(
                private $load,
                private $save,
            ) {
            }

            public function load(): array
            {
                return ($this->load)();
            }

            public function save(array $values): void
            {
                ($this->save)($values);
            }
        };

        $recordEncrypt = function (string $aad, string $ciphertext): void {
            $this->encryptCalls[] = ['aad' => $aad, 'ciphertext' => $ciphertext];
        };

        $secretBox = new class ($recordEncrypt) implements SecretBox {
            /**
             * @param callable(string, string): void $recordEncrypt
             */
            public function __construct(private $recordEncrypt)
            {
            }

            public function encrypt(string $plaintext, string $associatedData): string
            {
                $ciphertext = 'v1:' . base64_encode($associatedData . '|' . $plaintext);
                ($this->recordEncrypt)($associatedData, $ciphertext);

                return $ciphertext;
            }

            public function decrypt(string $envelope, string $associatedData): string
            {
                $decoded = base64_decode(substr($envelope, 3), true);

                if ($decoded === false || !str_starts_with($decoded, $associatedData . '|')) {
                    throw new RuntimeException('AAD mismatch.');
                }

                return substr($decoded, strlen($associatedData) + 1);
            }

            public function needsReencrypt(string $envelope): bool
            {
                return false;
            }
        };

        $recordInvalidate = function (array $tags): void {
            $clean = [];

            foreach ($tags as $tag) {
                if (is_string($tag)) {
                    $clean[] = $tag;
                }
            }

            $this->invalidatedTags[] = $clean;
        };

        $cache = new class ($recordInvalidate) implements TaggedCache {
            /**
             * @param callable(list<string>): void $recordInvalidate
             */
            public function __construct(private $recordInvalidate)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }

            public function set(string $key, mixed $value, int $ttlSeconds): bool
            {
                return true;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function has(string $key): bool
            {
                return false;
            }

            public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool
            {
                return true;
            }

            public function invalidateTags(array $tags): void
            {
                ($this->recordInvalidate)($tags);
            }
        };

        $recordChange = function (ResourceChange $change): void {
            $this->publishedChanges[] = $change;
        };

        $bus = new class ($recordChange) implements InvalidationBus {
            /**
             * @param callable(ResourceChange): void $recordChange
             */
            public function __construct(private $recordChange)
            {
            }

            public function publish(ResourceChange $change): void
            {
                ($this->recordChange)($change);
            }
        };

        $recordAudit = function (string $action, ?string $actor, string $outcome, array $metadata): void {
            $this->auditEntries[] = [
                'action' => $action,
                'actor' => $actor,
                'outcome' => $outcome,
                'metadata' => $metadata,
            ];
        };

        $audit = new class ($recordAudit) implements AuditLogger {
            /**
             * @param callable(string, ?string, string, array<string, scalar|null>): void $recordAudit
             */
            public function __construct(private $recordAudit)
            {
            }

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                ($this->recordAudit)($action, $actorUserId, $outcome, $metadata);
            }
        };

        return new SiteSettingsService($store, $secretBox, $cache, $bus, $audit);
    }

    private function adminActor(): Actor
    {
        return new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin']);
    }

    public function testAdminUpdatesSettingsEncryptsWriteOnlySecretsAndInvalidatesAffectedCaches(): void
    {
        $service = $this->createService();
        $admin = $this->adminActor();

        $smtpSecret = 'placeholder-smtp-secret-value-999';
        $dkimSecret = 'placeholder-dkim-private-key-value-888';

        $view = $service->update($admin, [
            'site_name' => 'Acme Q&A',
            'enabled_locales' => ['en', 'de'],
            'default_locale' => 'en',
            'registration_mode' => 'moderated',
            'mail_transport' => 'smtp',
            'mail_host' => 'smtp.example.com',
            'mail_port' => 587,
            'mail_from_address' => 'no-reply@example.com',
            'appearance_theme' => 'dark',
            'brand_accent_hex' => '#1d4ed8',
            'smtp_password' => $smtpSecret,
            'dkim_private_key' => $dkimSecret,
        ]);

        self::assertSame('Acme Q&A', $view->siteName);
        self::assertSame(['en', 'de'], $view->enabledLocales);
        self::assertSame('en', $view->defaultLocale);
        self::assertSame('moderated', $view->registrationMode);
        self::assertSame('smtp', $view->mailTransport);
        self::assertSame('smtp.example.com', $view->mailHost);
        self::assertSame(587, $view->mailPort);
        self::assertSame('dark', $view->appearanceTheme);
        self::assertSame('#1D4ED8', $view->brandAccentHex);
        self::assertTrue($view->hasSmtpPassword);
        self::assertTrue($view->hasDkimPrivateKey);
        self::assertFalse($view->hasAiProviderKey);

        // Plaintext secrets never exist in persisted store or audit entries.
        $storedJson = json_encode($this->storeData, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($smtpSecret, $storedJson);
        self::assertStringNotContainsString($dkimSecret, $storedJson);
        self::assertCount(2, $this->encryptCalls);
        self::assertSame('settings:smtp_password', $this->encryptCalls[0]['aad']);
        self::assertSame('settings:dkim_private_key', $this->encryptCalls[1]['aad']);

        $auditJson = json_encode($this->auditEntries, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($smtpSecret, $auditJson);
        self::assertStringNotContainsString($dkimSecret, $auditJson);

        // Affected cache tags and invalidation bus fired.
        self::assertCount(1, $this->invalidatedTags);
        self::assertContains('settings:site', $this->invalidatedTags[0]);
        self::assertContains('settings:appearance', $this->invalidatedTags[0]);
        self::assertContains('theme:dark', $this->invalidatedTags[0]);
        self::assertContains('locale:de', $this->invalidatedTags[0]);
        self::assertCount(1, $this->publishedChanges);
        self::assertSame(['en', 'de'], $this->publishedChanges[0]->locales);

        // Leaving secret fields blank preserves existing encrypted secrets; clear_ flag removes them.
        $afterThemeEdit = $service->update($admin, [
            'appearance_theme' => 'light',
            'smtp_password' => '',
        ]);
        self::assertTrue($afterThemeEdit->hasSmtpPassword);
        self::assertSame($this->encryptCalls[0]['ciphertext'], $this->storedValue('smtp_password_encrypted'));

        $afterClear = $service->update($admin, ['clear_smtp_password' => true]);
        self::assertFalse($afterClear->hasSmtpPassword);
        self::assertNull($this->storedValue('smtp_password_encrypted'));
    }

    private function storedValue(string $key): mixed
    {
        return $this->storeData[$key] ?? null;
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidSettingsProvider(): iterable
    {
        yield 'empty site name' => [['site_name' => '   ']];
        yield 'control chars in site name' => [['site_name' => "Bad\r\nName"]];
        yield 'invalid locale tag' => [['enabled_locales' => ['../etc']]];
        yield 'default locale outside enabled' => [['enabled_locales' => ['en'], 'default_locale' => 'de']];
        yield 'invalid registration mode' => [['registration_mode' => 'anyone']];
        yield 'invalid mail transport' => [['mail_transport' => 'shell']];
        yield 'smtp without host' => [['mail_transport' => 'smtp', 'mail_host' => '']];
        yield 'port out of range' => [['mail_port' => 70000]];
        yield 'invalid email' => [['mail_from_address' => 'not-an-email']];
        yield 'invalid theme' => [['appearance_theme' => 'neon']];
        yield 'invalid hex color' => [['brand_accent_hex' => 'javascript:alert(1)']];
    }

    /**
     * @param array<string, mixed> $invalidInput
     */
    #[DataProvider('invalidSettingsProvider')]
    public function testInvalidSettingsAreRejectedWithoutMutatingStoreOrCaches(array $invalidInput): void
    {
        $service = $this->createService();

        try {
            $service->update($this->adminActor(), $invalidInput);
            self::fail('Invalid settings input must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->storeData);
            self::assertSame([], $this->invalidatedTags);
            self::assertSame([], $this->publishedChanges);
        }
    }

    /**
     * @return iterable<string, array{Actor}>
     */
    public static function unauthorizedActorProvider(): iterable
    {
        yield 'anonymous' => [Actor::anonymous()];
        yield 'pending MFA admin' => [new Actor(userId: '1', state: Actor::STATE_PENDING_MFA, roles: ['admin'])];
        yield 'bearer token admin' => [new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], tokenScopes: ['admin:write'])];
        yield 'editor role' => [new Actor(userId: '2', state: Actor::STATE_AUTHENTICATED, roles: ['editor'])];
        yield 'member role' => [new Actor(userId: '3', state: Actor::STATE_AUTHENTICATED, roles: ['member'])];
    }

    #[DataProvider('unauthorizedActorProvider')]
    public function testNonAdminOrInvalidSessionsAreDeniedAndAudited(Actor $actor): void
    {
        $service = $this->createService();

        try {
            $service->update($actor, ['site_name' => 'Hijacked']);
            self::fail('Unauthorized actor must be denied.');
        } catch (RuntimeException) {
            self::assertCount(1, $this->auditEntries);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
            self::assertSame([], $this->storeData);
        }
    }

    public function testSettingsTemplateCompilesAndNeverEchoesWriteOnlySecrets(): void
    {
        $service = $this->createService();
        $secret = 'placeholder-never-echo-in-html-777';

        $view = $service->update($this->adminActor(), [
            'site_name' => 'QuestionAnswer <script>alert(1)</script>',
            'smtp_password' => $secret,
        ]);

        $templatePath = dirname(__DIR__, 3) . '/resources/views/admin/settings.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/admin/settings.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('admin/settings', [
            'settings' => $view,
            'formAction' => '/admin/settings',
            'csrfToken' => 'csrf-token-example',
        ]);

        self::assertStringContainsString('Configured — leave blank to keep', $html);
        self::assertStringContainsString('name="smtp_password" type="password" value="" autocomplete="new-password"', $html);
        self::assertStringNotContainsString($secret, $html);
        self::assertStringNotContainsString($this->encryptCalls[0]['ciphertext'], $html);
        self::assertStringNotContainsString('<script>', $html);
    }
}
