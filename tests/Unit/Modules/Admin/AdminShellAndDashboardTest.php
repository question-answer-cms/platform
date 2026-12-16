<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\AdminAccessMiddleware;
use QuestionAnswer\Modules\Admin\AdminDashboardService;
use QuestionAnswer\Modules\Admin\AdminRouteRegistry;
use QuestionAnswer\Modules\Admin\DashboardMetrics;
use RuntimeException;

#[CoversClass(AdminAccessMiddleware::class)]
#[CoversClass(AdminRouteRegistry::class)]
#[CoversClass(AdminDashboardService::class)]
#[CoversClass(DashboardMetrics::class)]
final class AdminShellAndDashboardTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-admin-shell-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
        mkdir($this->compiledDir . '/admin', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['/layouts/app.php', '/admin/dashboard.php'] as $rel) {
            if (is_file($this->compiledDir . $rel)) {
                unlink($this->compiledDir . $rel);
            }
        }

        foreach (['/layouts', '/admin', ''] as $rel) {
            if (is_dir($this->compiledDir . $rel)) {
                rmdir($this->compiledDir . $rel);
            }
        }
    }

    /**
     * Every admin route paired with every disallowed actor state and role (SEC-J-01 matrix).
     *
     * @return iterable<string, array{string, Actor, bool, int}>
     */
    public static function deniedRouteMatrix(): iterable
    {
        $anonymous = Actor::anonymous();
        $pendingAdmin = new Actor(userId: '1', state: Actor::STATE_PENDING_MFA, roles: ['admin']);
        $pendingEditor = new Actor(userId: '2', state: Actor::STATE_PENDING_MFA, roles: ['editor']);
        $member = new Actor(userId: '3', state: Actor::STATE_AUTHENTICATED, roles: ['member']);
        $contributor = new Actor(userId: '4', state: Actor::STATE_AUTHENTICATED, roles: ['contributor']);
        $noRole = new Actor(userId: '5', state: Actor::STATE_AUTHENTICATED, roles: []);
        $adminToken = new Actor(
            userId: '1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            tokenScopes: ['read'],
        );
        $adminWithoutMfa = new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin']);

        foreach (AdminRouteRegistry::routes() as $route) {
            $path = $route['path'];

            yield $path . ' denies anonymous' => [$path, $anonymous, false, 401];
            yield $path . ' denies pending_mfa admin' => [$path, $pendingAdmin, false, 401];
            yield $path . ' denies pending_mfa editor' => [$path, $pendingEditor, false, 401];
            yield $path . ' denies member' => [$path, $member, true, 403];
            yield $path . ' denies contributor' => [$path, $contributor, true, 403];
            yield $path . ' denies authenticated actor with no roles' => [$path, $noRole, true, 403];
            yield $path . ' denies API/MCP token actor even with admin role' => [$path, $adminToken, true, 403];
            yield $path . ' denies admin without MFA verification' => [$path, $adminWithoutMfa, false, 403];
        }
    }

    #[DataProvider('deniedRouteMatrix')]
    public function testEveryAdminRouteDeniesUnauthorizedRolesAndPendingMfaSessions(
        string $path,
        Actor $actor,
        bool $mfaVerified,
        int $expectedStatus,
    ): void {
        $middleware = new AdminAccessMiddleware(mfaRequiredRoles: ['admin']);
        $nextCalled = false;

        $request = (new Request('GET', $path))
            ->withAttribute('actor', $actor)
            ->withAttribute('mfa_verified', $mfaVerified);

        $response = $middleware->process($request, static function () use (&$nextCalled): Response {
            $nextCalled = true;

            return new Response(200, 'ok');
        });

        self::assertFalse($nextCalled, 'denied request must never reach the admin handler');
        self::assertSame($expectedStatus, $response->status);
        self::assertSame('no-store, private', $response->headers['Cache-Control'] ?? null);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
    }

    public function testEditorAccessesSharedRoutesOnlyAndIsDeniedAdminOnlyRoutes(): void
    {
        $middleware = new AdminAccessMiddleware(mfaRequiredRoles: ['admin']);
        $editor = new Actor(userId: '2', state: Actor::STATE_AUTHENTICATED, roles: ['editor']);

        foreach (AdminRouteRegistry::routes() as $route) {
            $request = (new Request('GET', $route['path']))->withAttribute('actor', $editor);
            $response = $middleware->process($request, static fn (): Response => new Response(200, 'ok'));

            if (in_array('editor', $route['roles'], true)) {
                self::assertSame(200, $response->status, 'editor should reach ' . $route['path']);
            } else {
                self::assertSame(403, $response->status, 'editor must be denied ' . $route['path']);
            }
        }
    }

    public function testAdminWithVerifiedMfaAccessesEveryAdminRouteWithNoStoreHeaders(): void
    {
        $middleware = new AdminAccessMiddleware(mfaRequiredRoles: ['admin']);
        $admin = new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin']);

        foreach (AdminRouteRegistry::routes() as $route) {
            $request = (new Request('GET', $route['path']))
                ->withAttribute('actor', $admin)
                ->withAttribute('mfa_verified', true);

            $response = $middleware->process($request, static fn (): Response => new Response(200, 'ok'));

            self::assertSame(200, $response->status, 'verified admin should reach ' . $route['path']);
            self::assertSame('no-store, private', $response->headers['Cache-Control'] ?? null);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        }
    }

    public function testEditorMfaRequirementAppliesWhenRolePolicyDemandsIt(): void
    {
        $middleware = new AdminAccessMiddleware(mfaRequiredRoles: ['admin', 'editor']);
        $editor = new Actor(userId: '2', state: Actor::STATE_AUTHENTICATED, roles: ['editor']);

        $withoutMfa = (new Request('GET', '/admin'))->withAttribute('actor', $editor);
        $denied = $middleware->process($withoutMfa, static fn (): Response => new Response(200, 'ok'));
        self::assertSame(403, $denied->status);

        $withMfa = $withoutMfa->withAttribute('mfa_verified', true);
        $allowed = $middleware->process($withMfa, static fn (): Response => new Response(200, 'ok'));
        self::assertSame(200, $allowed->status);
    }

    public function testDashboardServiceAggregatesContentQueueAndModerationMetrics(): void
    {
        $connection = new class () implements Connection {
            private int $calls = 0;

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                $this->calls++;

                return match ($this->calls) {
                    1 => [
                        'published_questions' => '42',
                        'published_answers' => '118',
                        'draft_nodes' => '5',
                        'pending_moderation' => '3',
                    ],
                    2 => [
                        'pending_jobs' => '7',
                        'failed_jobs' => '0',
                    ],
                    default => null,
                };
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };

        $service = new AdminDashboardService($connection);
        $admin = new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin']);

        $metrics = $service->metrics($admin);

        self::assertSame(42, $metrics->publishedQuestions);
        self::assertSame(118, $metrics->publishedAnswers);
        self::assertSame(5, $metrics->draftNodes);
        self::assertSame(3, $metrics->pendingModeration);
        self::assertSame(7, $metrics->pendingJobs);
        self::assertSame(0, $metrics->failedJobs);
        self::assertSame(DashboardMetrics::QUEUE_HEALTHY, $metrics->queueHealth);
    }

    public function testDashboardServiceDeniesPendingMfaActor(): void
    {
        $connection = new class () implements Connection {
            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };

        $service = new AdminDashboardService($connection);
        $pending = new Actor(userId: '1', state: Actor::STATE_PENDING_MFA, roles: ['admin']);

        $this->expectException(RuntimeException::class);

        $service->metrics($pending);
    }

    public function testAdminDashboardCompilesAndRendersInsideAppShell(): void
    {
        $root = dirname(__DIR__, 4);
        $compiler = new TemplateCompiler();

        foreach (['/layouts/app.php', '/admin/dashboard.php'] as $rel) {
            $source = file_get_contents($root . '/resources/views' . $rel);
            self::assertIsString($source);
            file_put_contents($this->compiledDir . $rel, $compiler->compile($source));
        }

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $metrics = new DashboardMetrics(
            publishedQuestions: 12,
            publishedAnswers: 34,
            draftNodes: 2,
            pendingModeration: 4,
            pendingJobs: 60,
            failedJobs: 0,
            queueHealth: DashboardMetrics::QUEUE_DEGRADED,
        );

        $dashboardHtml = $engine->render('admin/dashboard', [
            'heading' => 'Admin Dashboard',
            'metrics' => $metrics,
        ]);

        $pageHtml = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'Admin Dashboard — QuestionAnswer',
            'siteName' => 'QuestionAnswer Admin',
            'canonicalUrl' => 'https://example.com/admin',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Admin navigation',
            'mobileNavLabel' => 'Admin mobile navigation',
            'navItems' => AdminRouteRegistry::navItemsForRoles(['admin'], '/admin'),
            'content' => SafeHtml::fromSanitized($dashboardHtml),
            'footerText' => 'QuestionAnswer Admin',
        ]);

        self::assertStringContainsString('<h1 id="admin-dashboard-heading">Admin Dashboard</h1>', $pageHtml);
        self::assertStringContainsString('Content counts', $pageHtml);
        self::assertStringContainsString('Queue health', $pageHtml);
        self::assertStringContainsString('data-queue-health="degraded"', $pageHtml);
        self::assertStringContainsString('4 items awaiting review', $pageHtml);
        self::assertStringContainsString('/admin/users', $pageHtml);
        self::assertStringNotContainsString('<script>', $pageHtml);
        self::assertStringNotContainsString('<style>', $pageHtml);
    }
}
