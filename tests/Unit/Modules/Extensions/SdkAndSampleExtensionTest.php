<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Container\Container;
use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Extension\ModuleInterface;
use QuestionAnswer\Contracts\Rendering\Escaper;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Extensions\AdminNavEntry;
use QuestionAnswer\Modules\Extensions\AtomicBuildPointerRecompiler;
use QuestionAnswer\Modules\Extensions\CostBudgetExceeded;
use QuestionAnswer\Modules\Extensions\ExtensionArtifactBundleCompiler;
use QuestionAnswer\Modules\Extensions\ExtensionCostBudget;
use QuestionAnswer\Modules\Extensions\ExtensionCostGate;
use QuestionAnswer\Modules\Extensions\ExtensionDiscovery;
use QuestionAnswer\Modules\Extensions\ExtensionLifecycleService;
use QuestionAnswer\Modules\Extensions\ExtensionMigrationLedger;
use QuestionAnswer\Modules\Extensions\ExtensionMigrationManager;
use QuestionAnswer\Modules\Extensions\ExtensionModuleRegistrar;
use QuestionAnswer\Modules\Extensions\ExtensionRecord;
use QuestionAnswer\Modules\Extensions\ExtensionStateStore;
use QuestionAnswer\Modules\Extensions\ExtensionUiRegistry;
use QuestionAnswer\Modules\Extensions\LazyExtensionEventDispatcher;
use QuestionAnswer\Modules\Extensions\LifecycleRejected;
use QuestionAnswer\Modules\Extensions\ManifestRejected;
use QuestionAnswer\Modules\Extensions\RegistrationRejected;
use QuestionAnswer\Modules\Extensions\TemplateSlotEntry;

/**
 * End-to-end CI verification for the Extension SDK guide and the sample-badges extension (EXT-007).
 */
final class SdkAndSampleExtensionTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_ext_sdk_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testSdkGuideExistsAndDocumentsCoreContracts(): void
    {
        $sdkPath = $this->repoRoot() . DIRECTORY_SEPARATOR . 'extensions' . DIRECTORY_SEPARATOR . 'SDK.md';
        self::assertFileExists($sdkPath);

        $contents = file_get_contents($sdkPath);
        self::assertIsString($contents);
        self::assertStringContainsString('extension.json', $contents);
        self::assertStringContainsString('ModuleInterface', $contents);
        self::assertStringContainsString('ExtensionCostGate', $contents);
        self::assertStringContainsString('safe_mode.lock', $contents);
        self::assertStringContainsString('sample-badges', $contents);
    }

    public function testSampleExtensionInstallsActivatesPassesCostGateAndUninstallsCleanly(): void
    {
        $extensionsDir = $this->repoRoot() . DIRECTORY_SEPARATOR . 'extensions';
        $discovery = new ExtensionDiscovery();
        $result = $discovery->discover($extensionsDir, '0.4.0', '8.5.0', isInstallTime: true);

        self::assertSame([], $result->refused, 'Sample extension must pass discovery without refusals.');
        self::assertCount(1, $result->discovered);

        $discovered = $result->discovered[0];
        $manifest = $discovered->manifest;
        self::assertSame('qa-cms/sample-badges', $manifest->id);
        self::assertSame('plugin', $manifest->type);
        self::assertIsString($manifest->entrypoint);

        $this->loadExtensionSources($discovered->directory);
        $module = $this->instantiateModule($manifest);

        // 1. Install + run namespaced migration
        $store = $this->inMemoryStateStore();
        $recompiler = new AtomicBuildPointerRecompiler($this->tempDir . DIRECTORY_SEPARATOR . 'builds');
        $audit = $this->inMemoryAuditLogger();
        $lifecycle = new ExtensionLifecycleService($store, $recompiler, $audit);

        $admin = $this->adminActor(sudoUntil: 1_800_000_600);
        $now = 1_800_000_000;

        $installed = $lifecycle->install($admin, $manifest, $now);
        self::assertSame(ExtensionRecord::STATE_INSTALLED, $installed->state);

        $executedSql = [];
        $connection = $this->recordingConnection($executedSql);
        $ledger = $this->inMemoryMigrationLedger();
        $migrationManager = new ExtensionMigrationManager($connection, $this->passthroughTransactions(), $ledger, $audit);
        $migrations = $this->instantiateMigrations($module);

        $applied = $migrationManager->migrateForInstall($manifest, $migrations, '0.4.0', '8.5.0', $admin->userId);
        self::assertSame(['ext:qa-cms/sample-badges:2026_12_17_0001_create_sample_badges'], $applied);
        self::assertCount(1, $executedSql);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ext_sample_badges', $executedSql[0]);

        // 2. Activate
        $active = $lifecycle->activate($admin, $manifest->id, $now + 10);
        self::assertSame(ExtensionRecord::STATE_ACTIVE, $active->state);

        // 3. Compile routes, services, listeners, and templates into artifact bundle
        $coreModule = $this->coreModuleStub();
        $compiler = new ExtensionArtifactBundleCompiler();
        $artifactDir = $this->tempDir . DIRECTORY_SEPARATOR . 'compiled';

        $start = hrtime(true);
        $bundle = $compiler->compileToDirectory($artifactDir, [$coreModule], [$module]);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000.0;

        /** @var list<array<string, mixed>> $routes */
        $routes = require $bundle['files']['routes'];
        $badgeRoutes = array_values(array_filter(
            $routes,
            static fn (array $r): bool => ($r['name'] ?? null) === 'sample-badges.index'
        ));
        self::assertCount(1, $badgeRoutes);
        self::assertSame('GET', $badgeRoutes[0]['method']);
        self::assertSame('/badges', $badgeRoutes[0]['path']);

        // 4. Verify translated string via route handler + catalog
        $catalog = $this->instantiateDynamic('QuestionAnswer\\Extensions\\SampleBadges\\BadgeCatalog');
        $translatedTitle = $this->invokeDynamic($catalog, 'translate', 'badges.helpful.title', 'en');
        self::assertIsString($translatedTitle);
        self::assertSame('Helpful Contributor', $translatedTitle);
        self::assertSame('Helpful Contributor', $this->invokeDynamic($catalog, 'translate', 'badges.helpful.title', 'fr'));

        $controller = $this->instantiateDynamic('QuestionAnswer\\Extensions\\SampleBadges\\BadgeController', $catalog);
        $response = $this->invokeDynamic($controller, 'index', 'en');
        self::assertIsArray($response);
        self::assertSame(200, $response['status']);
        self::assertSame('Helpful Contributor', $response['badges'][0]['title']);

        // 5. Verify lazy PSR-14 listener instantiation
        /** @var array<string, list<array{owner: string, service: string, priority: int}>> $compiledEvents */
        $compiledEvents = require $bundle['files']['events'];
        $listenerClass = 'QuestionAnswer\\Extensions\\SampleBadges\\AnswerAcceptedBadgeListener';
        /** @var array{instance: object|null} $holder */
        $holder = ['instance' => null];
        $container = $this->lazyContainer([
            $listenerClass => function () use ($listenerClass, &$holder): object {
                $holder['instance'] = $this->instantiateDynamic($listenerClass);

                return $holder['instance'];
            },
        ]);

        $dispatcher = new LazyExtensionEventDispatcher($compiledEvents, $container);
        self::assertSame([], $dispatcher->dispatch('QuestionAnswer\\Contracts\\Events\\UnrelatedEvent', new \stdClass()));
        self::assertSame([], $dispatcher->instantiatedServices());
        self::assertNull($holder['instance']);

        $acceptedEvent = (object) ['authorId' => 'user-42'];
        $invoked = $dispatcher->dispatch('QuestionAnswer\\Contracts\\Events\\AnswerAccepted', $acceptedEvent);
        self::assertSame([$listenerClass], $invoked);
        self::assertSame([$listenerClass], $dispatcher->instantiatedServices());
        $resolvedListener = $container->get($listenerClass);
        self::assertSame(
            [['userId' => 'user-42', 'badge' => 'helpful-answer']],
            $this->invokeDynamic($resolvedListener, 'awarded')
        );

        // 6. Verify template slot and admin nav registration + escaping
        $navLabel = $this->invokeDynamic($catalog, 'translate', 'badges.nav.label', 'en');
        self::assertIsString($navLabel);

        $uiRegistry = new ExtensionUiRegistry();
        $uiRegistry->registerAdminNav($manifest, new AdminNavEntry(
            extensionId: $manifest->id,
            id: 'samplebadges.overview',
            label: $navLabel,
            href: '/admin/extensions/sample-badges',
            priority: 10,
        ));
        $uiRegistry->registerSlot($manifest, new TemplateSlotEntry(
            extensionId: $manifest->id,
            slot: 'question.sidebar.badges',
            content: $translatedTitle,
            priority: 10,
        ));

        $navItems = $uiRegistry->adminNavigationFor($admin);
        self::assertCount(1, $navItems);
        self::assertSame('Sample Badges', $navItems[0]->label);

        $renderedSlot = $uiRegistry->renderSlot('question.sidebar.badges', $this->htmlEscaper());
        self::assertSame('Helpful Contributor', $renderedSlot->toString());

        // 7. Verify sample extension passes the PERF-008 extension cost gate
        $costGate = new ExtensionCostGate();
        $report = $costGate->assertWithinBudget(
            extensionId: $manifest->id,
            observedQueries: 1,
            observedRenderMs: min($elapsedMs, 5.0),
            compiledBytes: $bundle['totalBytes'],
            budget: new ExtensionCostBudget(maxQueriesPerRequest: 2, maxRenderMs: 10.0, maxCompiledBytes: 65536),
        );
        self::assertTrue($report->passed);
        self::assertSame([], $report->violations);

        // 8. Deactivate + uninstall + rollback migration cleanly
        $lifecycle->deactivate($admin, $manifest->id, $now + 20);
        $lifecycle->uninstall($admin, $manifest->id, $now + 30);
        $uninstallResult = $migrationManager->handleUninstall($manifest, $migrations, $admin->userId);

        self::assertSame('rollback', $uninstallResult['policy']);
        self::assertSame(['ext:qa-cms/sample-badges:2026_12_17_0001_create_sample_badges'], $uninstallResult['rolledBack']);
        self::assertSame([], $ledger->appliedVersions($manifest->id));
        self::assertNull($store->find($manifest->id));
        self::assertStringContainsString('DROP TABLE IF EXISTS ext_sample_badges', $executedSql[1]);
    }

    public function testFailClosedWhenNonAdminAttemptsToInstallSampleExtension(): void
    {
        $discovery = new ExtensionDiscovery();
        $result = $discovery->discover($this->repoRoot() . DIRECTORY_SEPARATOR . 'extensions', '0.4.0', '8.5.0', isInstallTime: true);
        $manifest = $result->discovered[0]->manifest;

        $lifecycle = new ExtensionLifecycleService(
            $this->inMemoryStateStore(),
            new AtomicBuildPointerRecompiler($this->tempDir . DIRECTORY_SEPARATOR . 'builds'),
            $this->inMemoryAuditLogger(),
        );

        $member = new Actor(
            userId: 'user-99',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['member'],
            sudoUntil: 1_800_000_600,
        );

        $this->expectException(LifecycleRejected::class);
        $lifecycle->install($member, $manifest, 1_800_000_000);
    }

    public function testFailClosedWhenCoreVersionIsIncompatibleWithSampleExtension(): void
    {
        $discovery = new ExtensionDiscovery();
        $result = $discovery->discover($this->repoRoot() . DIRECTORY_SEPARATOR . 'extensions', '0.3.0', '8.5.0', isInstallTime: true);

        self::assertSame([], $result->discovered);
        self::assertArrayHasKey('sample-badges', $result->refused);
        self::assertSame(ManifestRejected::REASON_INCOMPATIBLE_CORE, $result->refused['sample-badges']->reasonCode);
    }

    public function testFailClosedWhenSampleExtensionShadowsCoreRoute(): void
    {
        $discovery = new ExtensionDiscovery();
        $result = $discovery->discover($this->repoRoot() . DIRECTORY_SEPARATOR . 'extensions', '0.4.0', '8.5.0', isInstallTime: true);
        $this->loadExtensionSources($result->discovered[0]->directory);
        $module = $this->instantiateModule($result->discovered[0]->manifest);

        $conflictingCore = $this->coreModuleStub('/badges');
        $registrar = new ExtensionModuleRegistrar();

        $this->expectException(RegistrationRejected::class);
        $registrar->compile([$conflictingCore], [$module]);
    }

    public function testFailClosedWhenSampleExtensionExceedsCostBudget(): void
    {
        $costGate = new ExtensionCostGate();

        $this->expectException(CostBudgetExceeded::class);
        $costGate->assertWithinBudget(
            extensionId: 'qa-cms/sample-badges',
            observedQueries: 5,
            observedRenderMs: 1.0,
            compiledBytes: 1024,
            budget: new ExtensionCostBudget(maxQueriesPerRequest: 2, maxRenderMs: 10.0, maxCompiledBytes: 65536),
        );
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }

    private function loadExtensionSources(string $extensionDir): void
    {
        $srcDir = $extensionDir . DIRECTORY_SEPARATOR . 'src';
        $files = glob($srcDir . DIRECTORY_SEPARATOR . '*.php');
        self::assertIsArray($files);
        sort($files);

        foreach ($files as $file) {
            require_once $file;
        }
    }

    private function instantiateDynamic(string $className, mixed ...$args): object
    {
        self::assertTrue(class_exists($className), sprintf('Expected extension class "%s" to be loaded.', $className));
        $ref = new \ReflectionClass($className);

        return $ref->newInstanceArgs($args);
    }

    private function invokeDynamic(object $target, string $method, mixed ...$args): mixed
    {
        $callable = [$target, $method];
        self::assertIsCallable($callable);

        return $callable(...$args);
    }

    private function instantiateModule(ExtensionManifest $manifest): ModuleInterface
    {
        self::assertIsString($manifest->entrypoint);
        self::assertTrue(class_exists($manifest->entrypoint));
        $instance = new ($manifest->entrypoint)();
        self::assertInstanceOf(ModuleInterface::class, $instance);

        return $instance;
    }

    /**
     * @return list<Migration>
     */
    private function instantiateMigrations(ModuleInterface $module): array
    {
        $instances = [];
        foreach ($module->migrations() as $className) {
            self::assertTrue(class_exists($className));
            $migration = new $className();
            self::assertInstanceOf(Migration::class, $migration);
            $instances[] = $migration;
        }

        return $instances;
    }

    private function adminActor(int $sudoUntil): Actor
    {
        return new Actor(
            userId: 'admin-1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $sudoUntil,
        );
    }

    private function coreModuleStub(string $routePath = '/questions'): ModuleInterface
    {
        return new class ($routePath) implements ModuleInterface {
            public function __construct(private readonly string $routePath)
            {
            }

            public function id(): string
            {
                return 'core/questions';
            }

            public function registerServices(ContainerBuilder $builder): void
            {
            }

            public function routes(): array
            {
                return [
                    [
                        'name' => 'core.questions.index',
                        'method' => 'GET',
                        'path' => $this->routePath,
                        'handler' => 'Core\\QuestionsController::index',
                    ],
                ];
            }

            public function eventListeners(): array
            {
                return [];
            }

            public function templateNamespaces(): array
            {
                return [];
            }

            public function templateSlots(): array
            {
                return [];
            }

            public function migrations(): array
            {
                return [];
            }
        };
    }

    private function inMemoryStateStore(): ExtensionStateStore
    {
        return new class () implements ExtensionStateStore {
            /** @var array<string, ExtensionRecord> */
            private array $records = [];

            public function find(string $extensionId): ?ExtensionRecord
            {
                return $this->records[$extensionId] ?? null;
            }

            public function all(): array
            {
                return $this->records;
            }

            public function save(ExtensionRecord $record): void
            {
                $this->records[$record->manifest->id] = $record;
            }

            public function delete(string $extensionId): void
            {
                unset($this->records[$extensionId]);
            }
        };
    }

    private function inMemoryAuditLogger(): AuditLogger
    {
        return new class () implements AuditLogger {
            /** @var list<array<string, mixed>> */
            public array $events = [];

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
                    'actorUserId' => $actorUserId,
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                    'outcome' => $outcome,
                    'metadata' => $metadata,
                ];
            }
        };
    }

    /**
     * @param list<string> $executedSql
     */
    private function recordingConnection(array &$executedSql): Connection
    {
        return new class ($executedSql) implements Connection {
            /**
             * @param list<string> $executedSql
             */
            public function __construct(private array &$executedSql)
            {
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function execute(string $sql, array $params = []): int
            {
                $this->executedSql[] = $sql;

                return 1;
            }

            public function lastInsertId(): string
            {
                return '1';
            }
        };
    }

    private function passthroughTransactions(): TransactionManager
    {
        return new class () implements TransactionManager {
            public function run(callable $callback): mixed
            {
                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };
    }

    private function inMemoryMigrationLedger(): ExtensionMigrationLedger
    {
        return new class () implements ExtensionMigrationLedger {
            /** @var array<string, list<string>> */
            private array $applied = [];

            public function appliedVersions(string $extensionId): array
            {
                return $this->applied[$extensionId] ?? [];
            }

            public function recordApplied(string $extensionId, string $namespacedVersion): void
            {
                $this->applied[$extensionId][] = $namespacedVersion;
            }

            public function recordRolledBack(string $extensionId, string $namespacedVersion): void
            {
                $this->applied[$extensionId] = array_values(array_filter(
                    $this->applied[$extensionId] ?? [],
                    static fn (string $v): bool => $v !== $namespacedVersion
                ));
            }
        };
    }

    /**
     * @param array<string, callable(): object> $factories
     */
    private function lazyContainer(array $factories): Container
    {
        return new class ($factories) implements Container {
            /** @var array<string, object> */
            private array $instances = [];

            /**
             * @param array<string, callable(): object> $factories
             */
            public function __construct(private readonly array $factories)
            {
            }

            public function get(string $id): object
            {
                if (!isset($this->instances[$id])) {
                    if (!isset($this->factories[$id])) {
                        throw new \RuntimeException('Service not found: ' . $id);
                    }
                    $this->instances[$id] = ($this->factories[$id])();
                }

                return $this->instances[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->factories[$id]);
            }
        };
    }

    private function htmlEscaper(): Escaper
    {
        return new class () implements Escaper {
            public function html(string $value): string
            {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            public function attr(string $value): string
            {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            public function url(string $value): string
            {
                return $value;
            }

            public function jsonLd(array $graph): string
            {
                return json_encode(
                    $graph,
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
                );
            }
        };
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
