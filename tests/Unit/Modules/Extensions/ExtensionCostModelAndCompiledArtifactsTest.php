<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Container\Container;
use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Contracts\Extension\ModuleInterface;
use QuestionAnswer\Modules\Extensions\CostBudgetExceeded;
use QuestionAnswer\Modules\Extensions\ExtensionArtifactBundleCompiler;
use QuestionAnswer\Modules\Extensions\ExtensionCostBudget;
use QuestionAnswer\Modules\Extensions\ExtensionCostGate;
use QuestionAnswer\Modules\Extensions\ExtensionCostReport;
use QuestionAnswer\Modules\Extensions\LazyExtensionEventDispatcher;
use RuntimeException;

#[CoversClass(ExtensionArtifactBundleCompiler::class)]
#[CoversClass(LazyExtensionEventDispatcher::class)]
#[CoversClass(ExtensionCostGate::class)]
#[CoversClass(ExtensionCostBudget::class)]
#[CoversClass(ExtensionCostReport::class)]
#[CoversClass(CostBudgetExceeded::class)]
final class ExtensionCostModelAndCompiledArtifactsTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qa-ext-perf-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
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

    private function sampleExtension(): ModuleInterface
    {
        return new class () implements ModuleInterface {
            public function id(): string
            {
                return 'acme/sample';
            }

            public function registerServices(ContainerBuilder $builder): void
            {
                $builder->register(new ServiceDefinition('acme.listener.published', \stdClass::class));
                $builder->register(new ServiceDefinition('acme.listener.answer', \stdClass::class));
            }

            public function migrations(): array
            {
                return [];
            }

            public function routes(): array
            {
                return [
                    ['name' => 'acme.hello', 'method' => 'GET', 'path' => '/ext/acme/hello', 'handler' => 'Acme\\Hello'],
                ];
            }

            public function eventListeners(): array
            {
                return [
                    'question.published' => [['service' => 'acme.listener.published', 'priority' => 20]],
                    'answer.created' => [['service' => 'acme.listener.answer', 'priority' => 10]],
                ];
            }

            public function templateNamespaces(): array
            {
                return ['acme' => '/extensions/acme/views'];
            }

            public function templateSlots(): array
            {
                return [
                    'question.sidebar' => [['template' => '@acme/widget.php', 'priority' => 30]],
                ];
            }
        };
    }

    public function testCompilesRoutesServicesListenersAndTemplatesDeterministically(): void
    {
        $compiler = new ExtensionArtifactBundleCompiler();
        $ext = $this->sampleExtension();

        $buildA = $compiler->compileToDirectory($this->tempDir . '/build-a', [], [$ext]);
        $buildB = $compiler->compileToDirectory($this->tempDir . '/build-b', [], [$ext]);

        // Deterministic compilation: identical inputs produce byte-identical artifacts and checksums.
        self::assertSame($buildA['checksum'], $buildB['checksum']);
        self::assertSame($buildA['totalBytes'], $buildB['totalBytes']);

        /** @var list<array<string, mixed>> $routes */
        $routes = require $buildA['files']['routes'];
        /** @var array<string, mixed> $services */
        $services = require $buildA['files']['services'];
        /** @var array<string, list<array{owner: string, service: string, priority: int}>> $events */
        $events = require $buildA['files']['events'];
        /** @var array<string, mixed> $templates */
        $templates = require $buildA['files']['templates'];

        self::assertCount(1, $routes);
        self::assertSame('/ext/acme/hello', $routes[0]['path']);
        self::assertArrayHasKey('acme.listener.published', $services['definitions']);
        self::assertArrayHasKey('question.published', $events);
        self::assertSame(['acme' => '/extensions/acme/views'], $templates['namespaces']);
        self::assertSame('@acme/widget.php', $templates['slots']['question.sidebar'][0]['template']);
    }

    public function testLazyEventDispatcherInstantiatesOnlyMatchingEventListeners(): void
    {
        $compiler = new ExtensionArtifactBundleCompiler();
        $build = $compiler->compileToDirectory($this->tempDir . '/lazy', [], [$this->sampleExtension()]);

        /** @var array<string, list<array{owner: string, service: string, priority: int}>> $compiledEvents */
        $compiledEvents = require $build['files']['events'];

        $received = [];
        $container = new class ($received) implements Container {
            /** @param list<string> $received */
            public function __construct(private array &$received)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === 'acme.listener.published') {
                    return function (object $event): void {
                        $this->received[] = 'published';
                    };
                }

                if ($id === 'acme.listener.answer') {
                    return function (object $event): void {
                        $this->received[] = 'answer';
                    };
                }

                throw new RuntimeException('Unknown service: ' . $id);
            }

            public function has(string $id): bool
            {
                return in_array($id, ['acme.listener.published', 'acme.listener.answer'], true);
            }
        };

        $dispatcher = new LazyExtensionEventDispatcher($compiledEvents, $container);

        // Before dispatch: zero listeners instantiated.
        self::assertSame([], $dispatcher->instantiatedServices());

        // Dispatch question.published: ONLY acme.listener.published is instantiated; acme.listener.answer stays uninstantiated.
        $invoked = $dispatcher->dispatch('question.published', new \stdClass());
        self::assertSame(['acme.listener.published'], $invoked);
        self::assertSame(['acme.listener.published'], $dispatcher->instantiatedServices());
        self::assertSame(['published'], $received);
    }

    public function testCostGatePassesWithinBudgetAndFailsClosedWhenQueryRenderOrSizeExceedsBudget(): void
    {
        $gate = new ExtensionCostGate();
        $budget = new ExtensionCostBudget(maxQueriesPerRequest: 2, maxRenderMs: 5.0, maxCompiledBytes: 10000);

        $ok = $gate->assertWithinBudget('acme/sample', 1, 1.8, 2048, $budget);
        self::assertTrue($ok->passed);
        self::assertSame([], $ok->violations);

        // Query budget exceeded.
        try {
            $gate->assertWithinBudget('acme/heavy-db', 5, 1.0, 1024, $budget);
            self::fail('Expected query budget failure.');
        } catch (CostBudgetExceeded $e) {
            self::assertFalse($e->report->passed);
            self::assertStringContainsString('queries 5 exceeds max 2', $e->getMessage());
        }

        // Render budget exceeded.
        try {
            $gate->assertWithinBudget('acme/slow-render', 0, 12.5, 1024, $budget);
            self::fail('Expected render budget failure.');
        } catch (CostBudgetExceeded $e) {
            self::assertStringContainsString('render time 12.50 ms exceeds max 5.00 ms', $e->getMessage());
        }

        // Compiled artifact size exceeded.
        try {
            $gate->assertWithinBudget('acme/bloated', 0, 1.0, 25000, $budget);
            self::fail('Expected compiled bytes budget failure.');
        } catch (CostBudgetExceeded $e) {
            self::assertStringContainsString('compiled artifact size 25000 bytes exceeds max 10000 bytes', $e->getMessage());
        }
    }
}
