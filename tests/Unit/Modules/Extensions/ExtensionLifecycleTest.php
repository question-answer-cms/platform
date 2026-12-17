<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Extensions\AtomicBuildPointerRecompiler;
use QuestionAnswer\Modules\Extensions\DependencyResolver;
use QuestionAnswer\Modules\Extensions\ExtensionLifecycleService;
use QuestionAnswer\Modules\Extensions\ExtensionRecord;
use QuestionAnswer\Modules\Extensions\ExtensionStateStore;
use QuestionAnswer\Modules\Extensions\LifecycleRejected;
use RuntimeException;

#[CoversClass(ExtensionLifecycleService::class)]
#[CoversClass(DependencyResolver::class)]
#[CoversClass(AtomicBuildPointerRecompiler::class)]
#[CoversClass(ExtensionRecord::class)]
#[CoversClass(LifecycleRejected::class)]
final class ExtensionLifecycleTest extends TestCase
{
    private const NOW = 1_797_000_000;

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ext-life-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->compiledDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }

    private function adminWithSudo(): Actor
    {
        return new Actor(
            userId: 'admin-1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: self::NOW + 300,
        );
    }

    /**
     * @param array<string, string> $dependencies
     */
    private function manifest(string $id, string $version = '1.0.0', array $dependencies = []): ExtensionManifest
    {
        return new ExtensionManifest(
            id: $id,
            name: 'Extension ' . $id,
            version: $version,
            type: 'plugin',
            coreConstraint: '^0.4',
            phpConstraint: '~8.5.0',
            license: 'Apache-2.0',
            entrypoint: 'Acme\\Ext\\Module',
            dependencies: $dependencies,
        );
    }

    private function makeStore(): ExtensionStateStore
    {
        return new class () implements ExtensionStateStore {
            /** @var array<string, ExtensionRecord> */
            private array $records = [];

            public function find(string $id): ?ExtensionRecord
            {
                return $this->records[$id] ?? null;
            }

            public function all(): array
            {
                return $this->records;
            }

            public function save(ExtensionRecord $record): void
            {
                $this->records[$record->manifest->id] = $record;
            }

            public function delete(string $id): void
            {
                unset($this->records[$id]);
            }
        };
    }

    /**
     * @param list<array{action: string, outcome: string, targetId: string}> $events
     */
    private function makeAudit(array &$events): AuditLogger
    {
        return new class ($events) implements AuditLogger {
            /**
             * @param list<array{action: string, outcome: string, targetId: string}> $events
             */
            public function __construct(private array &$events)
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
                $this->events[] = [
                    'action' => $action,
                    'outcome' => $outcome,
                    'targetId' => $targetId,
                ];
            }
        };
    }

    public function testFullLifecycleTransitionsAtomicallyRecompileAndAuditEachStep(): void
    {
        $events = [];
        $store = $this->makeStore();
        $recompiler = new AtomicBuildPointerRecompiler($this->compiledDir);
        $service = new ExtensionLifecycleService($store, $recompiler, $this->makeAudit($events));
        $admin = $this->adminWithSudo();

        $installed = $service->install($admin, $this->manifest('acme/base', '1.0.0'), self::NOW);
        self::assertSame(ExtensionRecord::STATE_INSTALLED, $installed->state);
        $buildAfterInstall = $recompiler->currentBuildId();
        self::assertNotNull($buildAfterInstall);

        $active = $service->activate($admin, 'acme/base', self::NOW + 1);
        self::assertSame(ExtensionRecord::STATE_ACTIVE, $active->state);
        $buildAfterActivate = $recompiler->currentBuildId();
        self::assertNotSame($buildAfterInstall, $buildAfterActivate);

        $updated = $service->update($admin, $this->manifest('acme/base', '1.1.0'), self::NOW + 2);
        self::assertSame('1.1.0', $updated->manifest->version);
        self::assertSame(ExtensionRecord::STATE_ACTIVE, $updated->state);
        $buildAfterUpdate = $recompiler->currentBuildId();
        self::assertNotSame($buildAfterActivate, $buildAfterUpdate);

        $inactive = $service->deactivate($admin, 'acme/base', self::NOW + 3);
        self::assertSame(ExtensionRecord::STATE_INACTIVE, $inactive->state);
        $buildAfterDeactivate = $recompiler->currentBuildId();
        self::assertNotSame($buildAfterUpdate, $buildAfterDeactivate);

        $service->uninstall($admin, 'acme/base', self::NOW + 4);
        self::assertNull($store->find('acme/base'));
        self::assertNotSame($buildAfterDeactivate, $recompiler->currentBuildId());

        self::assertSame(
            ['extension.install', 'extension.activate', 'extension.update', 'extension.deactivate', 'extension.uninstall'],
            array_column($events, 'action')
        );
        self::assertSame(
            ['success', 'success', 'success', 'success', 'success'],
            array_column($events, 'outcome')
        );
    }

    public function testFailedActivationLeavesPreviousBuildServingAndStateUnchanged(): void
    {
        $events = [];
        $store = $this->makeStore();
        $failOnBroken = static function (array $manifests): void {
            foreach ($manifests as $manifest) {
                if ($manifest->id === 'acme/broken') {
                    throw new RuntimeException('Route conflict during compile');
                }
            }
        };

        $recompiler = new AtomicBuildPointerRecompiler($this->compiledDir, $failOnBroken);
        $service = new ExtensionLifecycleService($store, $recompiler, $this->makeAudit($events));
        $admin = $this->adminWithSudo();

        $service->install($admin, $this->manifest('acme/good', '1.0.0'), self::NOW);
        $service->activate($admin, 'acme/good', self::NOW + 1);
        $service->install($admin, $this->manifest('acme/broken', '1.0.0'), self::NOW + 2);

        $servingBuildBeforeFailure = $recompiler->currentBuildId();
        self::assertNotNull($servingBuildBeforeFailure);

        try {
            $service->activate($admin, 'acme/broken', self::NOW + 3);
            self::fail('Expected activation compile failure.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_RECOMPILE_FAILED, $e->reasonCode);
        }

        // Previous build pointer is untouched and acme/broken stays installed (not active).
        self::assertSame($servingBuildBeforeFailure, $recompiler->currentBuildId());
        $brokenRecord = $store->find('acme/broken');
        self::assertNotNull($brokenRecord);
        self::assertSame(ExtensionRecord::STATE_INSTALLED, $brokenRecord->state);

        $lastEvent = $events[count($events) - 1];
        self::assertSame('extension.activate', $lastEvent['action']);
        self::assertSame('failure', $lastEvent['outcome']);
    }

    public function testEnforcesDependencyVersionConstraintsActiveDependentsAndCycleDetection(): void
    {
        $events = [];
        $store = $this->makeStore();
        $recompiler = new AtomicBuildPointerRecompiler($this->compiledDir);
        $service = new ExtensionLifecycleService($store, $recompiler, $this->makeAudit($events));
        $admin = $this->adminWithSudo();

        // Missing dependency refused on install.
        try {
            $service->install($admin, $this->manifest('acme/child', '1.0.0', ['acme/base' => '^1.0']), self::NOW);
            self::fail('Expected missing dependency refusal.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_MISSING_DEPENDENCY, $e->reasonCode);
        }

        $service->install($admin, $this->manifest('acme/base', '1.0.0'), self::NOW);
        $service->install($admin, $this->manifest('acme/child', '1.0.0', ['acme/base' => '^1.0']), self::NOW + 1);

        // Activating child before base is active is refused.
        try {
            $service->activate($admin, 'acme/child', self::NOW + 2);
            self::fail('Expected inactive dependency refusal.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_MISSING_DEPENDENCY, $e->reasonCode);
        }

        $service->activate($admin, 'acme/base', self::NOW + 3);
        $service->activate($admin, 'acme/child', self::NOW + 4);

        // Deactivating base while child is active is refused.
        try {
            $service->deactivate($admin, 'acme/base', self::NOW + 5);
            self::fail('Expected active dependents refusal.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_ACTIVE_DEPENDENTS, $e->reasonCode);
        }

        // Updating base to breaking 2.0.0 while child requires ^1.0 is refused.
        try {
            $service->update($admin, $this->manifest('acme/base', '2.0.0'), self::NOW + 6);
            self::fail('Expected incompatible dependent refusal.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_INCOMPATIBLE_DEPENDENCY, $e->reasonCode);
        }

        // Updating base to introduce a cycle (base -> child -> base) is refused.
        try {
            $service->update($admin, $this->manifest('acme/base', '1.2.0', ['acme/child' => '^1.0']), self::NOW + 7);
            self::fail('Expected dependency cycle refusal.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_DEPENDENCY_CYCLE, $e->reasonCode);
        }

        // 3-node cycle detection directly via DependencyResolver.
        $resolver = new DependencyResolver();
        $cycle = $resolver->detectCycle([
            'acme/a' => $this->manifest('acme/a', '1.0.0', ['acme/b' => '^1.0']),
            'acme/b' => $this->manifest('acme/b', '1.0.0', ['acme/c' => '^1.0']),
            'acme/c' => $this->manifest('acme/c', '1.0.0', ['acme/a' => '^1.0']),
        ]);
        self::assertSame(['acme/a', 'acme/b', 'acme/c', 'acme/a'], $cycle);
    }

    public function testDeniesNonAdminsPendingMfaAndExpiredStepUpFailClosed(): void
    {
        $events = [];
        $store = $this->makeStore();
        $recompiler = new AtomicBuildPointerRecompiler($this->compiledDir);
        $service = new ExtensionLifecycleService($store, $recompiler, $this->makeAudit($events));
        $manifest = $this->manifest('acme/secure', '1.0.0');

        // Anonymous denied.
        try {
            $service->install(Actor::anonymous(), $manifest, self::NOW);
            self::fail('Expected anonymous denial.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_UNAUTHORIZED, $e->reasonCode);
        }

        // Pending MFA admin denied (SEC-A-02).
        $pendingMfaAdmin = new Actor('admin-1', Actor::STATE_PENDING_MFA, ['admin'], null, self::NOW + 300);
        try {
            $service->install($pendingMfaAdmin, $manifest, self::NOW);
            self::fail('Expected pending_mfa denial.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_UNAUTHORIZED, $e->reasonCode);
        }

        // Editor with sudo denied (admin-only).
        $editor = new Actor('editor-1', Actor::STATE_AUTHENTICATED, ['editor'], null, self::NOW + 300);
        try {
            $service->install($editor, $manifest, self::NOW);
            self::fail('Expected non-admin denial.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_UNAUTHORIZED, $e->reasonCode);
        }

        // Admin with expired sudo denied (SEC-A-05).
        $expiredSudoAdmin = new Actor('admin-1', Actor::STATE_AUTHENTICATED, ['admin'], null, self::NOW - 1);
        try {
            $service->install($expiredSudoAdmin, $manifest, self::NOW);
            self::fail('Expected step-up denial.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_STEP_UP_REQUIRED, $e->reasonCode);
        }

        self::assertCount(4, $events);
        self::assertSame(['denied', 'denied', 'denied', 'denied'], array_column($events, 'outcome'));
    }
}
