<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Core\Cache\InMemoryCacheStore;
use QuestionAnswer\Core\Logging\SecretRedactor;
use QuestionAnswer\Modules\Admin\DiagnosticsBundleExporter;
use QuestionAnswer\Modules\Admin\LogViewerService;
use QuestionAnswer\Modules\Admin\SystemHealthService;
use RuntimeException;

/**
 * Verifies LOG-005: step-up re-authenticated admin diagnostics export containing
 * versions, capabilities, queue health, and recent redacted log lines, with seeded
 * secrets, personal data, and session IDs scrubbed and every download audited.
 */
final class DiagnosticsBundleExportTest extends TestCase
{
    private const NOW = 1797440000;

    private const FIXTURE_CRED = 'test-cred-0000';

    private const FIXTURE_EMAIL = 'ada.lovelace@example.org';

    private const FIXTURE_IP = '203.0.113.42';

    private const FIXTURE_SESSION = 'sess-9999-aaaa';

    private const FIXTURE_FULL_NAME = 'Ada Lovelace';

    /**
     * @var list<array{action: string, actor: ?string, outcome: string, metadata: array<string, scalar|null>}>
     */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->auditEntries = [];
    }

    private function exporter(): DiagnosticsBundleExporter
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret(self::FIXTURE_CRED);
        $redactor->registerSecret(self::FIXTURE_SESSION);

        $health = new SystemHealthService(
            cache: new InMemoryCacheStore(),
            redactor: $redactor,
            cacheDriver: 'file',
            storagePath: sys_get_temp_dir(),
            queueProbe: static fn (): array => [
                'queued' => 2,
                'failed' => 0,
                'runnerMode' => 'opportunistic',
                'lastRunAt' => '2026-12-16T17:50:00Z',
            ],
        );

        $logViewer = new LogViewerService(
            redactor: $redactor,
            reader: static fn (): array => [
                [
                    'timestamp' => '2026-12-16T17:55:00Z',
                    'level' => 'error',
                    'channel' => 'auth',
                    'message' => sprintf(
                        'Login retry for %s from %s using %s cookie PHPSESSID=%s',
                        self::FIXTURE_EMAIL,
                        self::FIXTURE_IP,
                        self::FIXTURE_CRED,
                        self::FIXTURE_SESSION,
                    ),
                    'context' => [
                        'email' => self::FIXTURE_EMAIL,
                        'client_ip' => self::FIXTURE_IP,
                        'session_id' => self::FIXTURE_SESSION,
                        'full_name' => self::FIXTURE_FULL_NAME,
                        'nested' => [
                            'note' => 'User ' . self::FIXTURE_EMAIL . ' on ' . self::FIXTURE_IP,
                        ],
                    ],
                    'request_id' => 'req-diag-1',
                ],
            ],
        );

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

        return new DiagnosticsBundleExporter(
            healthService: $health,
            logViewer: $logViewer,
            redactor: $redactor,
            audit: $audit,
            appVersion: '0.3.0',
            clock: static fn (): int => self::NOW,
        );
    }

    public function testStepUpAdminDownloadsScrubbedBundleAndAuditIsRecorded(): void
    {
        $sudoAdmin = new Actor(
            userId: '1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: self::NOW + 600,
        );

        $response = $this->exporter()->export($sudoAdmin);

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame('no-store, private', $response->headers['Cache-Control']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        $disposition = $response->headers['Content-Disposition'];
        self::assertIsString($disposition);
        self::assertStringContainsString('attachment; filename="qa-diagnostics-', $disposition);

        // Bundle contains versions, capabilities, queue health, and recent logs.
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('0.3.0', $decoded['versions']['app']);
        self::assertSame(PHP_VERSION, $decoded['versions']['php']);
        self::assertArrayHasKey('extensions', $decoded['capabilities']);
        self::assertSame(2, $decoded['queue']['queued']);
        self::assertSame(0, $decoded['queue']['failed']);
        self::assertCount(1, $decoded['recent_logs']);

        // Seeded secret, personal data (email, IP, full name), and session ID must never appear.
        self::assertStringNotContainsString(self::FIXTURE_CRED, $response->body);
        self::assertStringNotContainsString(self::FIXTURE_EMAIL, $response->body);
        self::assertStringNotContainsString(self::FIXTURE_IP, $response->body);
        self::assertStringNotContainsString(self::FIXTURE_SESSION, $response->body);
        self::assertStringNotContainsString(self::FIXTURE_FULL_NAME, $response->body);

        // Download is audited.
        self::assertCount(1, $this->auditEntries);
        self::assertSame('admin.diagnostics.export', $this->auditEntries[0]['action']);
        self::assertSame('1', $this->auditEntries[0]['actor']);
        self::assertSame('success', $this->auditEntries[0]['outcome']);
        self::assertSame(1, $this->auditEntries[0]['metadata']['log_entries']);
    }

    /**
     * @return iterable<string, array{Actor}>
     */
    public static function deniedActorProvider(): iterable
    {
        yield 'admin without step-up sudo' => [new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], sudoUntil: null)];
        yield 'admin with expired step-up sudo' => [new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], sudoUntil: self::NOW - 1)];
        yield 'pending MFA admin' => [new Actor(userId: '1', state: Actor::STATE_PENDING_MFA, roles: ['admin'], sudoUntil: self::NOW + 600)];
        yield 'bearer token admin' => [new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], tokenScopes: ['admin:read'], sudoUntil: self::NOW + 600)];
        yield 'editor with sudo' => [new Actor(userId: '2', state: Actor::STATE_AUTHENTICATED, roles: ['editor'], sudoUntil: self::NOW + 600)];
        yield 'anonymous' => [Actor::anonymous()];
    }

    #[DataProvider('deniedActorProvider')]
    public function testMissingStepUpOrNonAdminIsDeniedAndAudited(Actor $actor): void
    {
        try {
            $this->exporter()->export($actor);
            self::fail('Diagnostics export must require step-up re-authenticated admin.');
        } catch (RuntimeException) {
            self::assertCount(1, $this->auditEntries);
            self::assertSame('admin.diagnostics.export', $this->auditEntries[0]['action']);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
        }
    }
}
