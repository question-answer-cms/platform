<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Container;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Container\Container;
use QuestionAnswer\Core\Container\CompiledContainer;
use RuntimeException;
use stdClass;

#[CoversClass(CompiledContainer::class)]
final class CompiledContainerTest extends TestCase
{
    /**
     * @param array<string, Closure(Container): object> $factories
     * @param array<string, string>                     $aliases
     * @param list<string>                              $transient
     */
    private function container(
        array $factories,
        array $aliases = [],
        array $transient = [],
        int $maxSteps = 8,
        string $scope = 'core',
    ): CompiledContainer {
        return new CompiledContainer($scope, $factories, $aliases, $transient, $maxSteps);
    }

    /**
     * @return Closure(Container): object
     */
    private function singleton(): Closure
    {
        return static fn (Container $c): object => new stdClass();
    }

    public function testASharedServiceIsOneInstancePerContainer(): void
    {
        $container = $this->container(['clock' => $this->singleton()]);

        $first = $container->get('clock');
        $second = $container->get('clock');

        self::assertSame($first, $second, 'a shared service is built once');
    }

    public function testATransientServiceIsANewInstanceEachTime(): void
    {
        $container = $this->container(['request' => $this->singleton()], transient: ['request']);

        self::assertNotSame($container->get('request'), $container->get('request'));
    }

    public function testAnUnknownServiceThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No service is registered for "missing".');

        $this->container([])->get('missing');
    }

    public function testAnAliasResolvesToItsTarget(): void
    {
        $target = new stdClass();
        $container = $this->container(
            ['concrete.clock' => static fn (Container $c): object => $target],
            ['Clock' => 'concrete.clock']
        );

        self::assertSame($target, $container->get('Clock'));
        self::assertTrue($container->has('Clock'));
    }

    public function testAnAliasCycleIsDetectedBeforeAnyFactoryRuns(): void
    {
        $ran = false;
        $container = $this->container(
            ['a.one' => static function (Container $c) use (&$ran): object {
                $ran = true;

                return new stdClass();
            }],
            ['a.one' => 'b.two', 'b.two' => 'a.one']
        );

        try {
            $container->get('a.one');
            self::fail('an alias cycle must throw');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Alias cycle', $exception->getMessage());
            self::assertFalse($ran, 'the factory must not run while the alias map is broken');
        }
    }

    public function testAServiceCycleIsDetectedAndNamesTheChain(): void
    {
        $container = $this->container([
            'a' => static fn (Container $c): object => $c->get('b'),
            'b' => static fn (Container $c): object => $c->get('a'),
        ]);

        try {
            $container->get('a');
            self::fail('a service cycle must throw');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Circular service dependency', $exception->getMessage());
            self::assertStringContainsString('a', $exception->getMessage());
            self::assertStringContainsString('b', $exception->getMessage());
        }
    }

    public function testResolutionStaysInsideTheDeclaredStepBudget(): void
    {
        $container = $this->container(
            ['one' => $this->singleton(), 'target' => $this->singleton()],
            ['a' => 'one', 'b' => 'a', 'target' => 'b'],
            maxSteps: 8
        );

        self::assertNotNull($container->get('target'));
        self::assertLessThanOrEqual(8, $container->lastResolutionSteps(), 'a normal resolution stays within budget');
    }

    public function testAnOverlongAliasChainHitsTheBudgetInsteadOfLooping(): void
    {
        $container = $this->container(
            ['final' => $this->singleton()],
            ['a' => 'b', 'b' => 'c', 'c' => 'd', 'd' => 'final'],
            maxSteps: 2
        );

        $this->expectException(RuntimeException::class);

        $container->get('a');
    }

    public function testAFactoryChainLongerThanTheBudgetThrows(): void
    {
        $container = $this->container([
            'a' => static fn (Container $c): object => $c->get('b'),
            'b' => static fn (Container $c): object => $c->get('c'),
            'c' => $this->singleton(),
        ], maxSteps: 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeded the declared budget');

        $container->get('a');
    }

    public function testCoreScopeCannotReachIntoAModule(): void
    {
        $container = $this->container([
            'core.thing' => $this->singleton(),
            'module:questions.service' => $this->singleton(),
        ]);

        self::assertTrue($container->has('core.thing'));
        self::assertFalse($container->has('module:questions.service'), 'has() must respect the boundary too');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not visible');

        $container->get('module:questions.service');
    }

    public function testAModuleScopeResolvesItsOwnServicesAndCoreButNotAnotherModule(): void
    {
        $container = $this->container(
            [
                'core.thing' => $this->singleton(),
                'module:questions.service' => $this->singleton(),
                'module:search.service' => $this->singleton(),
                'ext:acme.widget.service' => $this->singleton(),
            ],
            scope: 'module:questions'
        );

        self::assertNotNull($container->get('core.thing'), 'core services are reachable from a module');
        self::assertNotNull($container->get('module:questions.service'), 'its own services are reachable');
        self::assertFalse($container->has('module:search.service'), 'a sibling module is isolated');
        self::assertFalse($container->has('ext:acme.widget.service'), 'an extension is isolated');
    }

    public function testAnExtensionScopeResolvesItsOwnServicesAndCoreOnly(): void
    {
        $container = $this->container(
            [
                'core.thing' => $this->singleton(),
                'ext:acme.widget.service' => $this->singleton(),
                'module:questions.service' => $this->singleton(),
            ],
            scope: 'ext:acme.widget'
        );

        self::assertNotNull($container->get('core.thing'));
        self::assertNotNull($container->get('ext:acme.widget.service'));
        self::assertFalse($container->has('module:questions.service'));
    }

    public function testAnEmptyScopeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CompiledContainer('', []);
    }

    public function testANonPositiveStepBudgetIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CompiledContainer('core', [], [], [], 0);
    }

    public function testATransientEntryNamingAnUnregisteredServiceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CompiledContainer('core', ['a' => $this->singleton()], [], ['typo']);
    }
}
