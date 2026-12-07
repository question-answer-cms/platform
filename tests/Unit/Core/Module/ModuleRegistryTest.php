<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Module;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Core\Container\ServiceDefinitionBuilder;
use QuestionAnswer\Core\Module\CompiledModules;
use QuestionAnswer\Core\Module\ModuleBuildFailed;
use QuestionAnswer\Core\Module\ModuleRegistry;
use stdClass;

#[CoversClass(ModuleRegistry::class)]
#[CoversClass(CompiledModules::class)]
#[CoversClass(ModuleBuildFailed::class)]
#[CoversClass(ServiceDefinitionBuilder::class)]
final class ModuleRegistryTest extends TestCase
{
    private function definition(string $id): ServiceDefinition
    {
        return new ServiceDefinition(id: $id, class: stdClass::class);
    }

    public function testMergesServicesRoutesListenersTemplatesAndMigrations(): void
    {
        $registry = new ModuleRegistry();

        $registry->addAll([
            new FakeModule(
                'core/questions',
                routes: [
                    ['name' => 'question.show', 'method' => 'get', 'path' => '/questions/{id:int}', 'handler' => 'question.controller::show'],
                ],
                listeners: ['question.published' => [['service' => 'question.listener', 'priority' => 10]]],
                templateNamespaces: ['questions' => '/src/questions/views'],
                templateSlots: ['question.after' => [['template' => 'questions::after', 'priority' => 5]]],
                migrations: [TestMigration::class],
                services: [$this->definition('question.listener')],
            ),
            new FakeModule(
                'ext/acme-widget',
                routes: [
                    ['name' => 'widget.show', 'method' => 'GET', 'path' => '/widget', 'handler' => 'widget.controller', 'group' => 'api', 'queryBudget' => 2],
                ],
                templateNamespaces: ['widget' => '/ext/widget/views'],
                services: [$this->definition('widget.controller')],
            ),
        ]);

        $compiled = $registry->compile();

        self::assertSame(['core/questions', 'ext/acme-widget'], $compiled->moduleIds);
        self::assertCount(2, $compiled->services);
        self::assertCount(2, $compiled->routes);
        self::assertSame('GET', $compiled->routes[0]['method'], 'methods are normalised');
        self::assertSame('core/questions', $compiled->routes[0]['module']);
        self::assertSame('api', $compiled->routes[1]['group']);
        self::assertSame(2, $compiled->routes[1]['queryBudget']);
        self::assertSame([['service' => 'question.listener', 'priority' => 10]], $compiled->listeners['question.published']);
        self::assertSame(['questions' => '/src/questions/views', 'widget' => '/ext/widget/views'], $compiled->templateNamespaces);
        self::assertSame([['template' => 'questions::after', 'priority' => 5]], $compiled->templateSlots['question.after']);
        self::assertSame([TestMigration::class], $compiled->migrations);
    }

    public function testADuplicateModuleIdFailsTheBuild(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/questions'));

        $this->expectException(ModuleBuildFailed::class);
        $this->expectExceptionMessage('registered twice');

        $registry->add(new FakeModule('core/questions'));
    }

    public function testAnEmptyModuleIdFailsTheBuild(): void
    {
        $this->expectException(ModuleBuildFailed::class);

        (new ModuleRegistry())->add(new FakeModule(''));
    }

    public function testARouteClashFailsTheBuildAndNamesBothModules(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', routes: [
            ['name' => 'a.show', 'method' => 'GET', 'path' => '/shared', 'handler' => 'A::show'],
        ]));
        $registry->add(new FakeModule('core/b', routes: [
            ['name' => 'b.show', 'method' => 'GET', 'path' => '/shared/', 'handler' => 'B::show'],
        ]));

        try {
            $registry->compile();
            self::fail('a route clash must fail the build');
        } catch (ModuleBuildFailed $failure) {
            self::assertStringContainsString('Route clash', $failure->getMessage());
            self::assertStringContainsString('core/a', $failure->getMessage());
            self::assertStringContainsString('core/b', $failure->getMessage());
        }
    }

    public function testTheSamePathWithADifferentMethodIsNotAClash(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', routes: [
            ['name' => 'a.show', 'method' => 'GET', 'path' => '/x', 'handler' => 'A::show'],
        ]));
        $registry->add(new FakeModule('core/b', routes: [
            ['name' => 'b.destroy', 'method' => 'DELETE', 'path' => '/x', 'handler' => 'B::destroy'],
        ]));

        self::assertCount(2, $registry->compile()->routes);
    }

    public function testARouteHandlerNamingAnUnregisteredServiceFailsTheBuild(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', routes: [
            ['name' => 'a.show', 'method' => 'GET', 'path' => '/x', 'handler' => 'missing.controller'],
        ]));

        $this->expectException(ModuleBuildFailed::class);
        $this->expectExceptionMessage('no module registered');

        $registry->compile();
    }

    public function testAClassHandlerIsNotTreatedAsAServiceId(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', routes: [
            ['name' => 'a.show', 'method' => 'GET', 'path' => '/x', 'handler' => 'QuestionAnswer\\Modules\\A\\Controller::show'],
        ]));

        self::assertCount(1, $registry->compile()->routes);
    }

    public function testAListenerNamingAnUnregisteredServiceFailsTheBuild(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', listeners: [
            'question.published' => [['service' => 'ghost.listener', 'priority' => 0]],
        ]));

        $this->expectException(ModuleBuildFailed::class);
        $this->expectExceptionMessage('ghost.listener');

        $registry->compile();
    }

    public function testSafeModeCompilesCoreModulesOnly(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule(
            'core/questions',
            routes: [['name' => 'q.show', 'method' => 'GET', 'path' => '/q', 'handler' => 'q.controller']],
            services: [$this->definition('q.controller')],
        ));
        $registry->add(new FakeModule(
            'ext/acme',
            routes: [['name' => 'acme.show', 'method' => 'GET', 'path' => '/acme', 'handler' => 'acme.controller']],
            services: [$this->definition('acme.controller')],
        ));

        $compiled = $registry->compile(safeMode: true);

        self::assertSame(['core/questions'], $compiled->moduleIds);
        self::assertArrayHasKey('q.controller', $compiled->services);
        self::assertArrayNotHasKey('acme.controller', $compiled->services);
        self::assertSame(['/q'], array_column($compiled->routes, 'path'));
    }

    public function testSafeModeKeepsAWorkingSiteWhenAnExtensionClashes(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', routes: [
            ['name' => 'core.home', 'method' => 'GET', 'path' => '/', 'handler' => 'A::home'],
        ]));
        $registry->add(new FakeModule('ext/b', routes: [
            ['name' => 'ext.home', 'method' => 'GET', 'path' => '/', 'handler' => 'B::home'],
        ]));

        $this->expectException(ModuleBuildFailed::class);
        $registry->compile();
    }

    public function testTheSameClashCompilesInSafeMode(): void
    {
        $registry = new ModuleRegistry();
        $registry->add(new FakeModule('core/a', routes: [
            ['name' => 'core.home', 'method' => 'GET', 'path' => '/', 'handler' => 'A::home'],
        ]));
        $registry->add(new FakeModule('ext/b', routes: [
            ['name' => 'ext.home', 'method' => 'GET', 'path' => '/', 'handler' => 'B::home'],
        ]));

        $compiled = $registry->compile(safeMode: true);

        self::assertSame(['core/a'], $compiled->moduleIds);
        self::assertCount(1, $compiled->routes);
    }

    public function testSafeModeIsDetectedFromTheLockFile(): void
    {
        $path = sys_get_temp_dir() . '/qa-safe-mode-' . bin2hex(random_bytes(6));

        self::assertFalse(ModuleRegistry::isSafeMode($path));

        file_put_contents($path, '');
        try {
            self::assertTrue(ModuleRegistry::isSafeMode($path));
        } finally {
            unlink($path);
        }
    }

    public function testRegisteringTwoDifferentDefinitionsForOneIdIsRejected(): void
    {
        $builder = new ServiceDefinitionBuilder();
        $builder->register(new ServiceDefinition(id: 'a', class: stdClass::class));

        $this->expectException(InvalidArgumentException::class);

        $builder->register(new ServiceDefinition(id: 'a', class: \ArrayObject::class));
    }

    public function testRegisteringTheSameDefinitionTwiceIsIdempotent(): void
    {
        $builder = new ServiceDefinitionBuilder();
        $builder->register(new ServiceDefinition(id: 'a', class: stdClass::class));
        $builder->register(new ServiceDefinition(id: 'a', class: stdClass::class));

        self::assertCount(1, $builder->definitions());
    }

    public function testAnAliasCannotPointAtItself(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ServiceDefinitionBuilder())->alias('a', 'a');
    }
}
