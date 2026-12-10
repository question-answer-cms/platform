<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Compiler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Core\Compiler\ArtifactCompiler;
use QuestionAnswer\Core\Compiler\ArtifactWriter;
use QuestionAnswer\Core\Compiler\CompileReport;
use QuestionAnswer\Core\Http\CompiledRouter;
use QuestionAnswer\Core\Module\CompiledModules;
use QuestionAnswer\Core\Module\ModuleRegistry;
use QuestionAnswer\Tests\Unit\Core\Module\FakeModule;
use stdClass;

#[CoversClass(ArtifactCompiler::class)]
#[CoversClass(CompileReport::class)]
final class ArtifactCompilerTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-compiled-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($this->directory);
    }

    private function modules(): CompiledModules
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule(
            'core/questions',
            routes: [
                ['name' => 'question.show', 'method' => 'GET', 'path' => '/questions/{id:int}', 'handler' => 'question.controller::show'],
            ],
            templateNamespaces: ['questions' => '/src/questions/views'],
            templateSlots: ['question.after' => [['template' => 'questions::after', 'priority' => 5]]],
            services: [new ServiceDefinition(id: 'question.controller', class: stdClass::class)],
        ));

        return $registry->compile();
    }

    private function compiler(): ArtifactCompiler
    {
        return new ArtifactCompiler(new ArtifactWriter($this->directory));
    }

    /**
     * @return mixed
     */
    private function artifact(string $name)
    {
        /** @var mixed $value */
        $value = require $this->directory . '/' . $name;

        return $value;
    }

    public function testItWritesEveryArtifactAndTheManifestLast(): void
    {
        $report = $this->compiler()->compile($this->modules(), ['app' => ['name' => 'QuestionAnswer']]);

        self::assertCount(5, $report->paths);
        self::assertStringEndsWith(ArtifactCompiler::MANIFEST, $report->paths[4], 'the manifest is written last');

        foreach ([ArtifactCompiler::CONFIG, ArtifactCompiler::ROUTES, ArtifactCompiler::CONTAINER, ArtifactCompiler::TEMPLATES, ArtifactCompiler::MANIFEST] as $name) {
            self::assertFileExists($this->directory . '/' . $name);
        }
    }

    public function testTheRoutesArtifactFeedsTheRouter(): void
    {
        $this->compiler()->compile($this->modules());

        /** @var array{routes: list<array<string, mixed>>} $artifact */
        $artifact = $this->artifact(ArtifactCompiler::ROUTES);

        $routes = array_map(static fn (array $route): array => [
            'methods' => [(string) $route['method']],
            'path' => (string) $route['path'],
            'name' => (string) $route['name'],
            'handler' => (string) $route['handler'],
            'group' => (string) $route['group'],
            'queryBudget' => (int) $route['queryBudget'],
            'cacheable' => (bool) $route['cacheable'],
        ], $artifact['routes']);

        $router = CompiledRouter::fromRoutes($routes);

        $match = $router->match('GET', '/questions/42');

        self::assertNotNull($match);
        self::assertSame('question.show', $match->name);
        self::assertSame(42, $match->parameters['id'] ?? null);
    }

    public function testTheContainerArtifactListsServicesAndTheirDependencies(): void
    {
        $this->compiler()->compile($this->modules());

        /** @var array{services: array<string, array<string, mixed>>} $artifact */
        $artifact = $this->artifact(ArtifactCompiler::CONTAINER);

        self::assertArrayHasKey('question.controller', $artifact['services']);
        self::assertSame(stdClass::class, $artifact['services']['question.controller']['class']);
        self::assertTrue($artifact['services']['question.controller']['shared']);
    }

    public function testTheConfigArtifactCarriesTheSiteConfiguration(): void
    {
        $this->compiler()->compile($this->modules(), ['app' => ['locale' => 'en']]);

        /** @var array{config: array<string, mixed>} $artifact */
        $artifact = $this->artifact(ArtifactCompiler::CONFIG);

        self::assertSame('en', $artifact['config']['app']['locale'] ?? null);
    }

    public function testTheTemplatesArtifactCarriesNamespacesAndSlots(): void
    {
        $this->compiler()->compile($this->modules());

        /** @var array{namespaces: array<string, string>, slots: array<string, list<array<string, mixed>>>} $artifact */
        $artifact = $this->artifact(ArtifactCompiler::TEMPLATES);

        self::assertSame('/src/questions/views', $artifact['namespaces']['questions'] ?? null);
        self::assertArrayHasKey('question.after', $artifact['slots']);
    }

    public function testTheManifestDescribesTheModulesAndAnArtifactHash(): void
    {
        $report = $this->compiler()->compile($this->modules());

        /** @var array{modules: list<string>, artifacts: array<string, string>, compiled_at: string} $manifest */
        $manifest = $this->artifact(ArtifactCompiler::MANIFEST);

        self::assertSame(['core/questions'], $manifest['modules']);
        self::assertArrayHasKey(ArtifactCompiler::ROUTES, $manifest['artifacts']);
        self::assertSame(64, strlen($manifest['artifacts'][ArtifactCompiler::ROUTES]));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $manifest['compiled_at']);
        self::assertNotSame('', $report->version);
    }

    public function testTheVersionChangesWhenTheInputChanges(): void
    {
        $first = $this->compiler()->compile($this->modules(), ['app' => ['locale' => 'en']]);
        $second = $this->compiler()->compile($this->modules(), ['app' => ['locale' => 'de']]);

        self::assertNotSame($first->version, $second->version);
    }

    public function testTheVersionIsStableForIdenticalInput(): void
    {
        $first = $this->compiler()->compile($this->modules(), ['app' => ['locale' => 'en']]);
        $second = $this->compiler()->compile($this->modules(), ['app' => ['locale' => 'en']]);

        self::assertSame($first->version, $second->version, 'a rebuild must not churn a cache key');
    }

    public function testRecompilingReplacesTheArtifacts(): void
    {
        $compiler = $this->compiler();
        $compiler->compile($this->modules(), ['app' => ['locale' => 'en']]);
        $compiler->compile($this->modules(), ['app' => ['locale' => 'de']]);

        /** @var array{config: array<string, mixed>} $artifact */
        $artifact = $this->artifact(ArtifactCompiler::CONFIG);

        self::assertSame('de', $artifact['config']['app']['locale'] ?? null);
    }
}
