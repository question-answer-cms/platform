<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Modules\Installer\DeploymentUrlConfig;
use QuestionAnswer\Modules\Installer\HealthCheckResult;
use QuestionAnswer\Modules\Installer\HealthEndpointController;
use QuestionAnswer\Modules\Installer\HealthProbe;
use QuestionAnswer\Modules\Installer\InstallationLock;
use QuestionAnswer\Modules\Installer\InstallerLockMiddleware;
use QuestionAnswer\Modules\Installer\SubdirectoryRequestNormalizer;
use RuntimeException;

/**
 * Positive and fail-closed negative tests for the post-install lock and
 * non-disclosing health endpoint (INS-005, SEC-J-01).
 */
final class LockAndHealthChecksTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qacms_ins005_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testInstallerRoutesWorkBeforeLockAndReturn404AfterLock(): void
    {
        $lock = new InstallationLock($this->tempDir);
        $middleware = new InstallerLockMiddleware($lock);

        self::assertFalse($lock->isLocked());
        self::assertNull($lock->metadata());

        // Before locking, installer routes pass through.
        $before = $middleware->process(
            new Request('GET', '/install/step-1'),
            static fn (Request $req): Response => new Response(200, 'installer:' . $req->path),
        );
        self::assertSame(200, $before->status);
        self::assertSame('installer:/install/step-1', $before->body);

        // Lock the installation.
        $lock->lock('0.5.0', 1734500000);
        self::assertTrue($lock->isLocked());
        self::assertSame(['installed_at' => 1734500000, 'version' => '0.5.0'], $lock->metadata());

        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0600, fileperms($lock->lockFilePath()) & 0777);
        }

        // All installer route variants (including uppercase bypass attempts) return generic 404.
        $nextCalled = false;

        foreach (['/install', '/install/', '/install/step-2', '/INSTALL/step-2', '/setup', '/setup/admin'] as $path) {
            $response = $middleware->process(
                new Request('GET', $path),
                static function (Request $req) use (&$nextCalled): Response {
                    $nextCalled = true;

                    return new Response(200, $req->path);
                },
            );

            self::assertSame(404, $response->status, "Locked installer path {$path} must return 404.");
            self::assertSame('Not Found', $response->body);
            self::assertStringNotContainsStringIgnoringCase('install', $response->body);
            self::assertStringNotContainsStringIgnoringCase('lock', $response->body);
            self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        }

        self::assertFalse($nextCalled);

        // Non-installer routes (including prefix-similar slugs) continue unaffected.
        foreach (['/', '/questions/42', '/installations', '/setup-guide'] as $allowedPath) {
            $ok = $middleware->process(
                new Request('GET', $allowedPath),
                static fn (Request $req): Response => new Response(200, 'ok:' . $req->path),
            );

            self::assertSame(200, $ok->status);
            self::assertSame('ok:' . $allowedPath, $ok->body);
        }
    }

    public function testSubdirectoryFallbackInstallerRouteIsAlsoBlockedWith404AfterLock(): void
    {
        $lock = new InstallationLock($this->tempDir);
        $lock->lock('0.5.0', 1734500000);

        $normalizer = new SubdirectoryRequestNormalizer(
            new DeploymentUrlConfig('https://example.com', '/qa', rewriteEnabled: false),
        );
        $lockMiddleware = new InstallerLockMiddleware($lock);
        $reachedCount = 0;

        $response = $normalizer->process(
            new Request('GET', '/qa/index.php/install/database'),
            static function (Request $req) use ($lockMiddleware, &$reachedCount): Response {
                return $lockMiddleware->process(
                    $req,
                    static function () use (&$reachedCount): Response {
                        $reachedCount++;

                        return new Response(200, 'should-not-run');
                    },
                );
            },
        );

        self::assertSame(404, $response->status);
        self::assertSame(0, $reachedCount);
    }

    public function testLockRefusesDoubleLockAndFailsClosedWhenLockFileIsCorrupted(): void
    {
        $lock = new InstallationLock($this->tempDir);
        $lock->lock('0.5.0', 1734500000);

        try {
            $lock->lock('0.5.1', 1734500001);
            self::fail('Re-locking an already locked installation must fail.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Corrupt the lock file on disk — must still fail closed as locked.
        file_put_contents($lock->lockFilePath(), '{corrupted-json');
        self::assertTrue($lock->isLocked());
        self::assertNull($lock->metadata());

        $middleware = new InstallerLockMiddleware($lock);
        $response = $middleware->process(
            new Request('GET', '/install'),
            static fn (): Response => new Response(200, 'should-not-run'),
        );
        self::assertSame(404, $response->status);
    }

    public function testHealthEndpointHidesVersionsAndDiagnosticsFromAnonymousNonAdminAndPendingMfa(): void
    {
        $lock = new InstallationLock($this->tempDir);
        $lock->lock('0.5.0-secret-tag', 1734500000);

        $controller = new HealthEndpointController(
            lock: $lock,
            probes: [
                $this->createProbe('database', true, 'MariaDB 10.11.9 connected'),
                $this->createProbe('storage', true, 'writable /var/www/private/storage'),
            ],
            appVersion: '0.5.0-secret-tag',
            phpVersion: '8.5.13-custom',
            clock: static fn (): int => 1734500123,
        );

        $unprivilegedCallers = [
            new Request('GET', '/healthz'),
            (new Request('GET', '/healthz'))->withAttribute('actor', Actor::anonymous()),
            (new Request('GET', '/healthz'))->withAttribute(
                'actor',
                new Actor(userId: 'u-1', state: Actor::STATE_AUTHENTICATED, roles: ['member']),
            ),
            (new Request('GET', '/healthz'))->withAttribute(
                'actor',
                new Actor(userId: 'a-1', state: Actor::STATE_PENDING_MFA, roles: ['admin']),
            ),
        ];

        foreach ($unprivilegedCallers as $request) {
            $response = $controller->handle($request);

            self::assertSame(200, $response->status);
            self::assertSame('{"status":"ok"}', $response->body);
            self::assertStringNotContainsString('0.5.0', $response->body);
            self::assertStringNotContainsString('8.5.13', $response->body);
            self::assertStringNotContainsString('MariaDB', $response->body);
            self::assertStringNotContainsString('storage', $response->body);
            self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type'] ?? null);
            self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        }

        // HEAD returns 200 with empty body.
        $headResponse = $controller->handle(new Request('HEAD', '/healthz'));
        self::assertSame(200, $headResponse->status);
        self::assertSame('', $headResponse->body);

        // POST returns 405 with Allow: GET, HEAD.
        $postResponse = $controller->handle(new Request('POST', '/healthz'));
        self::assertSame(405, $postResponse->status);
        self::assertSame('GET, HEAD', $postResponse->headers['Allow'] ?? null);
    }

    public function testHealthEndpointFailsClosedWithoutLeakingExceptionsOrVersionsWhenDegraded(): void
    {
        $lock = new InstallationLock($this->tempDir);

        // Before lock exists -> degraded 503 for anonymous caller.
        $unlockedController = new HealthEndpointController(
            lock: $lock,
            probes: [$this->createProbe('database', true, 'ok')],
            appVersion: '0.5.0',
            phpVersion: '8.5.13',
        );
        $unlockedResponse = $unlockedController->handle(new Request('GET', '/healthz'));
        self::assertSame(503, $unlockedResponse->status);
        self::assertSame('{"status":"degraded"}', $unlockedResponse->body);

        // Locked, but one probe throws a sensitive exception -> degraded 503 with zero leakage.
        $lock->lock('0.5.0', 1734500000);
        $throwingController = new HealthEndpointController(
            lock: $lock,
            probes: [
                $this->createProbe('storage', true, 'ok'),
                $this->createThrowingProbe('SQLSTATE[HY000] MySQL 8.4.3 host=10.0.0.5'),
            ],
            appVersion: '0.5.0',
            phpVersion: '8.5.13',
        );

        $anonResponse = $throwingController->handle(new Request('GET', '/healthz'));
        self::assertSame(503, $anonResponse->status);
        self::assertSame('{"status":"degraded"}', $anonResponse->body);
        self::assertStringNotContainsString('SQLSTATE', $anonResponse->body);
        self::assertStringNotContainsString('10.0.0.5', $anonResponse->body);
        self::assertStringNotContainsString('8.4.3', $anonResponse->body);
    }

    public function testHealthEndpointReturnsFullDiagnosticsToAuthenticatedAdmin(): void
    {
        $lock = new InstallationLock($this->tempDir);
        $lock->lock('0.5.0', 1734500000);

        $controller = new HealthEndpointController(
            lock: $lock,
            probes: [
                $this->createProbe('database', true, 'connected'),
                $this->createProbe('storage', true, 'writable'),
            ],
            appVersion: '0.5.0',
            phpVersion: '8.5.13',
            clock: static fn (): int => 1734500123,
        );

        $adminRequest = (new Request('GET', '/healthz'))->withAttribute(
            'actor',
            new Actor(userId: 'admin-1', state: Actor::STATE_AUTHENTICATED, roles: ['admin']),
        );

        $response = $controller->handle($adminRequest);
        self::assertSame(200, $response->status);
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
        self::assertSame('Cookie', $response->headers['Vary'] ?? null);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ok', $decoded['status']);
        self::assertTrue($decoded['installed']);
        self::assertSame(['app' => '0.5.0', 'php' => '8.5.13'], $decoded['versions']);
        self::assertSame(gmdate('c', 1734500123), $decoded['checked_at']);
        self::assertSame(
            [
                ['name' => 'database', 'status' => 'ok', 'detail' => 'connected'],
                ['name' => 'storage', 'status' => 'ok', 'detail' => 'writable'],
            ],
            $decoded['checks'],
        );
    }

    private function createProbe(string $name, bool $healthy, string $detail): HealthProbe
    {
        return new class ($name, $healthy, $detail) implements HealthProbe {
            public function __construct(
                private readonly string $name,
                private readonly bool $healthy,
                private readonly string $detail,
            ) {
            }

            public function check(): HealthCheckResult
            {
                return new HealthCheckResult($this->name, $this->healthy, $this->detail);
            }
        };
    }

    private function createThrowingProbe(string $message): HealthProbe
    {
        return new class ($message) implements HealthProbe {
            public function __construct(private readonly string $message)
            {
            }

            public function check(): HealthCheckResult
            {
                throw new RuntimeException($this->message);
            }
        };
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);

        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;

            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
