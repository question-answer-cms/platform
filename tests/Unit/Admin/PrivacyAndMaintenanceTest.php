<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\MaintenanceModeMiddleware;
use QuestionAnswer\Modules\Admin\MaintenanceState;
use QuestionAnswer\Modules\Admin\PrivacyAndMaintenanceService;
use QuestionAnswer\Modules\Admin\PrivacyAndMaintenanceStore;
use QuestionAnswer\Modules\Admin\PrivacyRequestRecord;
use RuntimeException;

/**
 * Verifies ADMIN-006: admin-only privacy export/deletion handling, maintenance mode
 * toggling (answering others with 503 + Retry-After), surgical cache tag invalidation,
 * failed job retry, per-action authorization, audit logging, and SSR escaping.
 */
final class PrivacyAndMaintenanceTest extends TestCase
{
    private const NOW = 1797470000;

    private string $compiledDir = '';

    /**
     * @var array<string, PrivacyRequestRecord>
     */
    private array $requests = [];

    private MaintenanceState $maintenanceState;

    /**
     * @var array<string, bool>
     */
    private array $failedJobs = [];

    /**
     * @var list<string>
     */
    private array $retriedJobs = [];

    /**
     * @var list<list<string>>
     */
    private array $invalidatedTagBatches = [];

    /**
     * @var list<array{action: string, actor: ?string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>
     */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->requests = [
            'pr-exp-1' => new PrivacyRequestRecord(
                id: 'pr-exp-1',
                userId: 'u-42',
                type: 'export',
                status: 'pending',
                requestedAt: self::NOW - 600,
            ),
            'pr-del-1' => new PrivacyRequestRecord(
                id: 'pr-del-1',
                userId: 'u-43',
                type: 'deletion',
                status: 'pending',
                requestedAt: self::NOW - 500,
            ),
        ];
        $this->maintenanceState = new MaintenanceState(enabled: false);
        $this->failedJobs = ['job-99' => true];
        $this->retriedJobs = [];
        $this->invalidatedTagBatches = [];
        $this->auditEntries = [];

        $this->compiledDir = sys_get_temp_dir() . '/qa-admin-006-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/admin', 0700, true);
    }

    protected function tearDown(): void
    {
        $compiled = $this->compiledDir . '/admin/privacy-maintenance.php';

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

    private function createStore(): PrivacyAndMaintenanceStore
    {
        $find = fn (string $id): ?PrivacyRequestRecord => $this->requests[$id] ?? null;
        $list = function (?string $status): array {
            $out = [];

            foreach ($this->requests as $req) {
                if ($status === null || $req->status === $status) {
                    $out[] = $req;
                }
            }

            return $out;
        };
        $completeExport = function (string $id, string $by, int $at): PrivacyRequestRecord {
            $existing = $this->requests[$id];
            $done = new PrivacyRequestRecord(
                id: $existing->id,
                userId: $existing->userId,
                type: $existing->type,
                status: 'completed',
                requestedAt: $existing->requestedAt,
                handledAt: $at,
                handledBy: $by,
                artifactRef: 'exports/' . $existing->id . '.json',
            );
            $this->requests[$id] = $done;

            return $done;
        };
        $completeDeletion = function (string $id, string $by, int $at): PrivacyRequestRecord {
            $existing = $this->requests[$id];
            $done = new PrivacyRequestRecord(
                id: $existing->id,
                userId: $existing->userId,
                type: $existing->type,
                status: 'completed',
                requestedAt: $existing->requestedAt,
                handledAt: $at,
                handledBy: $by,
            );
            $this->requests[$id] = $done;

            return $done;
        };
        $getMaint = fn (): MaintenanceState => $this->maintenanceState;
        $setMaint = function (MaintenanceState $state): MaintenanceState {
            $this->maintenanceState = $state;

            return $state;
        };
        $retryJob = function (string $jobId): bool {
            if (!isset($this->failedJobs[$jobId])) {
                return false;
            }

            unset($this->failedJobs[$jobId]);
            $this->retriedJobs[] = $jobId;

            return true;
        };

        return new class (
            $find,
            $list,
            $completeExport,
            $completeDeletion,
            $getMaint,
            $setMaint,
            $retryJob,
        ) implements PrivacyAndMaintenanceStore {
            /**
             * @param callable(string): ?PrivacyRequestRecord $find
             * @param callable(?string): list<PrivacyRequestRecord> $list
             * @param callable(string, string, int): PrivacyRequestRecord $completeExport
             * @param callable(string, string, int): PrivacyRequestRecord $completeDeletion
             * @param callable(): MaintenanceState $getMaint
             * @param callable(MaintenanceState): MaintenanceState $setMaint
             * @param callable(string): bool $retryJob
             */
            public function __construct(
                private readonly mixed $find,
                private readonly mixed $list,
                private readonly mixed $completeExport,
                private readonly mixed $completeDeletion,
                private readonly mixed $getMaint,
                private readonly mixed $setMaint,
                private readonly mixed $retryJob,
            ) {
            }

            public function findPrivacyRequest(string $requestId): ?PrivacyRequestRecord
            {
                return ($this->find)($requestId);
            }

            public function listPrivacyRequests(?string $status = null): array
            {
                return ($this->list)($status);
            }

            public function completePrivacyExport(
                string $requestId,
                string $handledBy,
                int $handledAt,
            ): PrivacyRequestRecord {
                return ($this->completeExport)($requestId, $handledBy, $handledAt);
            }

            public function completePrivacyDeletion(
                string $requestId,
                string $handledBy,
                int $handledAt,
            ): PrivacyRequestRecord {
                return ($this->completeDeletion)($requestId, $handledBy, $handledAt);
            }

            public function getMaintenanceState(): MaintenanceState
            {
                return ($this->getMaint)();
            }

            public function setMaintenanceState(MaintenanceState $state): MaintenanceState
            {
                return ($this->setMaint)($state);
            }

            public function retryFailedJob(string $jobId): bool
            {
                return ($this->retryJob)($jobId);
            }
        };
    }

    private function createService(?PrivacyAndMaintenanceStore $store = null): PrivacyAndMaintenanceService
    {
        $invalidate = function (array $tags): void {
            /** @var list<string> $tags */
            $this->invalidatedTagBatches[] = $tags;
        };

        $cache = new class ($invalidate) implements TaggedCache {
            /**
             * @param callable(list<string>): void $invalidate
             */
            public function __construct(private readonly mixed $invalidate)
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

            public function setWithTags(
                string $key,
                mixed $value,
                int $ttlSeconds,
                array $tags,
                int $staleSeconds = 0,
            ): bool {
                return true;
            }

            public function invalidateTags(array $tags): void
            {
                ($this->invalidate)($tags);
            }
        };

        $recordAudit = function (
            string $action,
            ?string $actor,
            string $targetId,
            string $outcome,
            array $metadata,
        ): void {
            /** @var array<string, scalar|null> $metadata */
            $this->auditEntries[] = [
                'action' => $action,
                'actor' => $actor,
                'targetId' => $targetId,
                'outcome' => $outcome,
                'metadata' => $metadata,
            ];
        };

        $audit = new class ($recordAudit) implements AuditLogger {
            /**
             * @param callable(string, ?string, string, string, array<string, scalar|null>): void $recorder
             */
            public function __construct(private readonly mixed $recorder)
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
                ($this->recorder)($action, $actorUserId, $targetId, $outcome, $metadata);
            }
        };

        return new PrivacyAndMaintenanceService(
            $store ?? $this->createStore(),
            $cache,
            $audit,
            static fn (): int => self::NOW,
        );
    }

    private function admin(bool $withSudo = true): Actor
    {
        return new Actor(
            userId: 'u-admin',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $withSudo ? self::NOW + 600 : null,
        );
    }

    public function testAdminProcessesPrivacyExportAndAudits(): void
    {
        $service = $this->createService();
        $admin = $this->admin(withSudo: false);

        self::assertCount(2, $service->listPrivacyRequests($admin, 'pending'));

        $completed = $service->processPrivacyExport($admin, 'pr-exp-1');
        self::assertSame('completed', $completed->status);
        self::assertSame('exports/pr-exp-1.json', $completed->artifactRef);
        self::assertCount(1, $this->auditEntries);
        self::assertSame('admin.privacy.export', $this->auditEntries[0]['action']);
        self::assertSame('success', $this->auditEntries[0]['outcome']);
        self::assertSame('u-42', $this->auditEntries[0]['metadata']['subject_user_id']);
    }

    public function testAdminPrivacyDeletionRequiresConfirmationAndStepUp(): void
    {
        $service = $this->createService();
        $adminSudo = $this->admin(withSudo: true);
        $adminNoSudo = $this->admin(withSudo: false);

        try {
            $service->processPrivacyDeletion($adminSudo, 'pr-del-1', confirmed: false);
            self::fail('Unconfirmed privacy deletion must be refused.');
        } catch (RuntimeException) {
            self::assertSame('confirmation_required', $this->auditEntries[0]['metadata']['reason']);
        }

        try {
            $service->processPrivacyDeletion($adminNoSudo, 'pr-del-1', confirmed: true);
            self::fail('Privacy deletion without step-up must be refused.');
        } catch (RuntimeException) {
            self::assertSame('step_up_required', $this->auditEntries[1]['metadata']['reason']);
        }

        $completed = $service->processPrivacyDeletion($adminSudo, 'pr-del-1', confirmed: true);
        self::assertSame('completed', $completed->status);
        self::assertSame('admin.privacy.deletion', $this->auditEntries[2]['action']);
        self::assertSame('success', $this->auditEntries[2]['outcome']);
    }

    public function testMaintenanceModeTogglesAuditsAndAnswersNonAdminsWith503RetryAfter(): void
    {
        $store = $this->createStore();
        $service = $this->createService($store);
        $middleware = new MaintenanceModeMiddleware($store);
        $admin = $this->admin();
        $next = static fn (Request $req): Response => new Response(200, 'ok');

        // Disabled by default: anonymous visitor reaches the app.
        $openResponse = $middleware->process(new Request('GET', '/questions'), $next);
        self::assertSame(200, $openResponse->status);

        // Enable maintenance mode with Retry-After: 600.
        $state = $service->setMaintenanceMode($admin, true, 600, 'Upgrading database.');
        self::assertTrue($state->enabled);
        self::assertSame('admin.maintenance.mode', $this->auditEntries[0]['action']);
        self::assertTrue($this->auditEntries[0]['metadata']['enabled']);

        // Anonymous visitor gets 503 + Retry-After + no-store.
        $anonResponse = $middleware->process(new Request('GET', '/questions'), $next);
        self::assertSame(503, $anonResponse->status);
        self::assertSame('600', $anonResponse->headers['Retry-After'] ?? null);
        self::assertSame('no-store, private', $anonResponse->headers['Cache-Control'] ?? null);
        self::assertSame('nosniff', $anonResponse->headers['X-Content-Type-Options'] ?? null);
        self::assertSame('Upgrading database.', $anonResponse->body);

        // Editor and bearer-token admin also receive 503.
        $editorReq = new Request('GET', '/questions', attributes: [
            'actor' => new Actor('u-ed', Actor::STATE_AUTHENTICATED, ['editor']),
        ]);
        self::assertSame(503, $middleware->process($editorReq, $next)->status);

        $tokenAdminReq = new Request('GET', '/admin/maintenance', attributes: [
            'actor' => new Actor('u-admin', Actor::STATE_AUTHENTICATED, ['admin'], tokenScopes: ['admin:write']),
        ]);
        self::assertSame(503, $middleware->process($tokenAdminReq, $next)->status);

        // Interactive authenticated admin session passes through.
        $adminReq = new Request('GET', '/admin/maintenance', attributes: ['actor' => $admin]);
        self::assertSame(200, $middleware->process($adminReq, $next)->status);
    }

    public function testAdminCanInvalidateCacheTagsAndRetryFailedJobsWithAudit(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        $count = $service->invalidateCacheTags($admin, ['question:42', 'locale:en', 'question:42']);
        self::assertSame(2, $count);
        self::assertSame([['question:42', 'locale:en']], $this->invalidatedTagBatches);
        self::assertSame('admin.maintenance.cache.invalidate', $this->auditEntries[0]['action']);

        $service->retryJob($admin, 'job-99');
        self::assertSame(['job-99'], $this->retriedJobs);
        self::assertSame('admin.maintenance.job.retry', $this->auditEntries[1]['action']);
        self::assertSame('job-99', $this->auditEntries[1]['targetId']);
    }

    /**
     * @return iterable<string, array{Actor}>
     */
    public static function nonAdminActorProvider(): iterable
    {
        yield 'anonymous' => [Actor::anonymous()];
        yield 'member' => [
            new Actor('u-mem', Actor::STATE_AUTHENTICATED, ['member'], sudoUntil: self::NOW + 600),
        ];
        yield 'editor' => [
            new Actor('u-ed', Actor::STATE_AUTHENTICATED, ['editor'], sudoUntil: self::NOW + 600),
        ];
        yield 'moderator' => [
            new Actor('u-mod', Actor::STATE_AUTHENTICATED, ['moderator'], sudoUntil: self::NOW + 600),
        ];
        yield 'pending MFA admin' => [
            new Actor('u-admin', Actor::STATE_PENDING_MFA, ['admin'], sudoUntil: self::NOW + 600),
        ];
        yield 'bearer token admin' => [
            new Actor(
                'u-admin',
                Actor::STATE_AUTHENTICATED,
                ['admin'],
                tokenScopes: ['admin:write'],
                sudoUntil: self::NOW + 600,
            ),
        ];
    }

    #[DataProvider('nonAdminActorProvider')]
    public function testEveryActionDeniesAndAuditsNonAdminActors(Actor $actor): void
    {
        $service = $this->createService();
        $actions = [
            fn () => $service->processPrivacyExport($actor, 'pr-exp-1'),
            fn () => $service->processPrivacyDeletion($actor, 'pr-del-1', confirmed: true),
            fn () => $service->setMaintenanceMode($actor, true, 300),
            fn () => $service->invalidateCacheTags($actor, ['question:1']),
            fn () => $service->retryJob($actor, 'job-99'),
        ];

        foreach ($actions as $call) {
            try {
                $call();
                self::fail('Non-admin actor must be denied.');
            } catch (RuntimeException) {
                // Expected fail-closed denial.
            }
        }

        self::assertCount(5, $this->auditEntries);

        foreach ($this->auditEntries as $entry) {
            self::assertSame('denied', $entry['outcome']);
            self::assertSame('forbidden', $entry['metadata']['reason']);
        }
    }

    public function testRejectsInvalidCacheTagAndMissingJobId(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        try {
            $service->invalidateCacheTags($admin, ['bad tag!']);
            self::fail('Invalid cache tag must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->invalidatedTagBatches);
        }

        $this->expectException(InvalidArgumentException::class);
        $service->retryJob($admin, 'nonexistent-job');
    }

    public function testPrivacyMaintenanceTemplateCompilesAndEscapesValues(): void
    {
        $templatePath = dirname(__DIR__, 3) . '/resources/views/admin/privacy-maintenance.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/admin/privacy-maintenance.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('admin/privacy-maintenance', [
            'requests' => array_values($this->requests),
            'maintenance' => new MaintenanceState(
                enabled: true,
                retryAfterSeconds: 600,
                message: 'Back soon <script>alert(1)</script>',
            ),
            'privacyAction' => '/admin/privacy',
            'maintenanceAction' => '/admin/maintenance',
            'cacheAction' => '/admin/maintenance/cache',
            'jobRetryAction' => '/admin/maintenance/jobs',
            'csrfToken' => 'csrf-privacy-maint-example',
        ]);

        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('csrf-privacy-maint-example', $html);
        self::assertStringContainsString('pr-exp-1', $html);
    }
}
