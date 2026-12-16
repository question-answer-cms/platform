<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Cache\InMemoryCacheStore;
use QuestionAnswer\Core\Logging\SecretRedactor;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\AdminAccessMiddleware;
use QuestionAnswer\Modules\Admin\LogViewerService;
use QuestionAnswer\Modules\Admin\SystemHealthService;
use RuntimeException;

/**
 * Verifies ADMIN-005: system health page (PHP, extensions, cache, queue, job runner,
 * disk state), redacted log viewer with filters, strict admin-only access on both pages,
 * and zero secret leakage using the real SecretRedactor (SEC-D-01).
 */
final class SystemHealthAndLogViewerTest extends TestCase
{
    private const FIXTURE_DB_VALUE = 'fixture-db-val-1111';

    private const FIXTURE_HEADER_VALUE = 'fixture-hdr-val-2222';

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-admin-005-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/admin', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['health.php', 'logs.php'] as $file) {
            $path = $this->compiledDir . '/admin/' . $file;

            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($this->compiledDir . '/admin')) {
            rmdir($this->compiledDir . '/admin');
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function adminActor(): Actor
    {
        return new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin']);
    }

    private function redactor(): SecretRedactor
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret(self::FIXTURE_DB_VALUE);
        $redactor->registerSecret(self::FIXTURE_HEADER_VALUE);

        return $redactor;
    }

    private function healthService(): SystemHealthService
    {
        return new SystemHealthService(
            cache: new InMemoryCacheStore(),
            redactor: $this->redactor(),
            cacheDriver: 'file-cache (dsn=' . self::FIXTURE_DB_VALUE . ')',
            storagePath: $this->compiledDir,
            queueProbe: static fn (): array => [
                'queued' => 4,
                'failed' => 1,
                'runnerMode' => 'opportunistic',
                'lastRunAt' => '2026-12-16T17:00:00Z',
            ],
        );
    }

    private function logViewer(): LogViewerService
    {
        return new LogViewerService(
            redactor: $this->redactor(),
            reader: static fn (): array => [
                [
                    'timestamp' => '2026-12-16T16:50:00Z',
                    'level' => 'info',
                    'channel' => 'app',
                    'message' => 'Cache warmed successfully.',
                    'context' => ['locale' => 'en'],
                    'request_id' => 'req-1',
                ],
                [
                    'timestamp' => '2026-12-16T16:55:00Z',
                    'level' => 'warning',
                    'channel' => 'mail',
                    'message' => 'SMTP auth failed using ' . self::FIXTURE_DB_VALUE . ' <script>alert(1)</script>',
                    'context' => [
                        'password' => self::FIXTURE_DB_VALUE,
                        'authorization' => 'Bearer ' . self::FIXTURE_HEADER_VALUE,
                    ],
                    'request_id' => 'req-2',
                ],
                [
                    'timestamp' => '2026-12-16T17:00:00Z',
                    'level' => 'error',
                    'channel' => 'security',
                    'message' => 'Rejected token Bearer ' . self::FIXTURE_HEADER_VALUE,
                    'context' => ['token' => self::FIXTURE_HEADER_VALUE],
                    'request_id' => 'req-3',
                ],
            ],
        );
    }

    public function testSystemHealthReportsRuntimeMetricsAndRedactsSecretsInRenderedHtml(): void
    {
        $snapshot = $this->healthService()->inspect($this->adminActor());

        self::assertSame(PHP_VERSION, $snapshot->phpVersion);
        self::assertArrayHasKey('mbstring', $snapshot->extensions);
        self::assertArrayHasKey('sodium', $snapshot->extensions);
        self::assertTrue($snapshot->cacheOperational);
        self::assertSame(4, $snapshot->queuedJobs);
        self::assertSame(1, $snapshot->failedJobs);
        self::assertSame('opportunistic', $snapshot->jobRunnerMode);
        self::assertSame('2026-12-16T17:00:00Z', $snapshot->jobRunnerLastRunAt);
        self::assertTrue($snapshot->storageWritable);
        self::assertStringNotContainsString(self::FIXTURE_DB_VALUE, $snapshot->cacheDriver);

        $templatePath = dirname(__DIR__, 3) . '/resources/views/admin/health.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/admin/health.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('admin/health', ['health' => $snapshot]);

        self::assertStringContainsString('System Health', $html);
        self::assertStringContainsString(PHP_VERSION, $html);
        self::assertStringContainsString('Operational', $html);
        self::assertStringContainsString('4 queued / 1 failed', $html);
        self::assertStringNotContainsString(self::FIXTURE_DB_VALUE, $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testLogViewerRedactsSecretsFiltersEntriesAndBlocksSecretOracleSearch(): void
    {
        $viewer = $this->logViewer();
        $admin = $this->adminActor();

        $all = $viewer->listEntries($admin);
        self::assertCount(3, $all);
        // Newest-first ordering.
        self::assertSame('2026-12-16T17:00:00Z', $all[0]->timestamp);

        $serialized = json_encode($all, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::FIXTURE_DB_VALUE, $serialized);
        self::assertStringNotContainsString(self::FIXTURE_HEADER_VALUE, $serialized);

        // Filtering by level and channel.
        $warnings = $viewer->listEntries($admin, level: 'warning', channel: 'mail');
        self::assertCount(1, $warnings);
        self::assertSame('mail', $warnings[0]->channel);

        // Searching for a seeded secret returns 0 results (redaction happens before search).
        $secretSearch = $viewer->listEntries($admin, search: self::FIXTURE_DB_VALUE);
        self::assertSame([], $secretSearch);

        // Render log viewer template and verify XSS escaping + zero secret leakage.
        $templatePath = dirname(__DIR__, 3) . '/resources/views/admin/logs.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/admin/logs.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('admin/logs', [
            'entries' => $all,
            'filterAction' => '/admin/logs',
            'selectedLevel' => '',
            'selectedChannel' => '',
            'searchQuery' => '',
        ]);

        self::assertStringContainsString('System Logs (Redacted)', $html);
        self::assertStringNotContainsString(self::FIXTURE_DB_VALUE, $html);
        self::assertStringNotContainsString(self::FIXTURE_HEADER_VALUE, $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testLogViewerRejectsInvalidLevelFilter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->logViewer()->listEntries($this->adminActor(), level: 'not-a-level');
    }

    /**
     * @return iterable<string, array{Actor}>
     */
    public static function nonAdminActorProvider(): iterable
    {
        yield 'anonymous' => [Actor::anonymous()];
        yield 'pending MFA admin' => [new Actor(userId: '1', state: Actor::STATE_PENDING_MFA, roles: ['admin'])];
        yield 'bearer token admin' => [new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], tokenScopes: ['admin:read'])];
        yield 'editor role' => [new Actor(userId: '2', state: Actor::STATE_AUTHENTICATED, roles: ['editor'])];
        yield 'member role' => [new Actor(userId: '3', state: Actor::STATE_AUTHENTICATED, roles: ['member'])];
    }

    #[DataProvider('nonAdminActorProvider')]
    public function testBothHealthAndLogPagesAreStrictlyAdminOnly(Actor $actor): void
    {
        $middleware = new AdminAccessMiddleware();

        foreach (['/admin/health', '/admin/logs'] as $path) {
            $request = new Request(
                method: 'GET',
                path: $path,
                attributes: ['actor' => $actor, 'mfa_verified' => true],
            );
            $response = $middleware->process($request, static fn (Request $r): Response => new Response(200, 'ok'));
            self::assertContains($response->status, [401, 403], sprintf('Route %s must deny non-admin actor.', $path));
        }

        try {
            $this->healthService()->inspect($actor);
            self::fail('SystemHealthService must reject non-admin actor.');
        } catch (RuntimeException) {
            // Expected fail-closed behavior.
        }

        $this->expectException(RuntimeException::class);
        $this->logViewer()->listEntries($actor);
    }
}
