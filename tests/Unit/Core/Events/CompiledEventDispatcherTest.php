<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Events;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Container\Container;
use QuestionAnswer\Contracts\Events\DomainEvent;
use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Core\Events\CompiledEventDispatcher;
use QuestionAnswer\Core\Events\EventMapBuilder;
use QuestionAnswer\Core\Events\ListenerDefinition;
use QuestionAnswer\Core\Events\StoppableEvent;
use RuntimeException;
use stdClass;

#[CoversClass(CompiledEventDispatcher::class)]
#[CoversClass(EventMapBuilder::class)]
#[CoversClass(ListenerDefinition::class)]
final class CompiledEventDispatcherTest extends TestCase
{
    public function testListenersRunInDescendingPriorityWithFifoTies(): void
    {
        $trace = [];
        $event = $this->domainEvent('question.published', '2026-12-07T00:00:00Z');
        $eventClass = $event::class;

        $builder = new EventMapBuilder();
        $builder->listen($eventClass, 'listener.low', priority: -10);
        $builder->listen($eventClass, 'listener.default.first', priority: 0);
        $builder->listen($eventClass, 'listener.high', priority: 100);
        $builder->listen($eventClass, 'listener.default.second', priority: 0);
        $builder->listen($eventClass, 'listener.medium', priority: 50);

        $built = [];
        $container = $this->container([
            'listener.low' => function () use (&$trace): object {
                return $this->recordingListener('low', $trace);
            },
            'listener.default.first' => function () use (&$trace): object {
                return $this->recordingListener('default-1', $trace);
            },
            'listener.high' => function () use (&$trace): object {
                return $this->recordingListener('high', $trace);
            },
            'listener.default.second' => function () use (&$trace): object {
                return $this->recordingListener('default-2', $trace);
            },
            'listener.medium' => function () use (&$trace): object {
                return $this->recordingListener('medium', $trace);
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container);
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame(['high', 'medium', 'default-1', 'default-2', 'low'], $trace);
    }

    public function testListenersAreBuiltLazilyOnlyWhenTheirEventFires(): void
    {
        $trace = [];
        $event = $this->domainEvent('question.published', '2026-12-07T00:00:00Z');
        $otherEvent = new stdClass();

        $builder = new EventMapBuilder();
        $builder->listen($event::class, 'listener.sample');
        $builder->listen($otherEvent::class, 'listener.other');

        $built = [];
        $container = $this->container([
            'listener.sample' => function () use (&$trace): object {
                return $this->recordingListener('sample', $trace);
            },
            'listener.other' => function () use (&$trace): object {
                return $this->recordingListener('other', $trace);
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container);

        self::assertSame([], $built, 'constructing the dispatcher must not build any listener');

        $dispatcher->dispatch($event);

        self::assertSame(['listener.sample'], $built);
        self::assertSame(['sample'], $trace);
    }

    public function testStoppableEventStopsPropagationWithoutBuildingLaterListeners(): void
    {
        $trace = [];
        $stopped = false;
        $event = $this->stoppableEvent($stopped);

        $builder = new EventMapBuilder();
        $builder->listen($event::class, 'listener.stopper', priority: 10);
        $builder->listen($event::class, 'listener.never', priority: 0);

        $built = [];
        $container = $this->container([
            'listener.stopper' => static function () use (&$trace, &$stopped): object {
                return new class ($trace, $stopped) {
                    /** @var list<string> */
                    private array $trace;

                    private bool $stopped;

                    /**
                     * @param list<string> $trace
                     */
                    public function __construct(array &$trace, bool &$stopped)
                    {
                        $this->trace = &$trace;
                        $this->stopped = &$stopped;
                    }

                    public function __invoke(object $event): void
                    {
                        $this->trace[] = 'stopper';
                        $this->stopped = true;
                    }
                };
            },
            'listener.never' => function () use (&$trace): object {
                return $this->recordingListener('never', $trace);
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container);
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertTrue($event->isPropagationStopped());
        self::assertSame(['stopper'], $trace);
        self::assertSame(
            ['listener.stopper'],
            $built,
            'a listener after propagation stops must not even be instantiated'
        );
    }

    public function testAlreadyStoppedEventConstructsZeroListeners(): void
    {
        $trace = [];
        $stopped = true;
        $event = $this->stoppableEvent($stopped);

        $builder = new EventMapBuilder();
        $builder->listen($event::class, 'listener.one');

        $built = [];
        $container = $this->container([
            'listener.one' => function () use (&$trace): object {
                return $this->recordingListener('one', $trace);
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container);
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame([], $built);
        self::assertSame([], $trace);
    }

    public function testDispatchesDomainEventsRegisteredByClassAndByEventName(): void
    {
        $trace = [];
        $event = $this->domainEvent('question.published', '2026-12-07T00:00:00Z');

        $builder = new EventMapBuilder();
        $builder->listen($event::class, 'listener.by_class', priority: 10);
        $builder->listen('question.published', 'listener.by_name', priority: 5, method: 'handlePublished');

        $built = [];
        $container = $this->container([
            'listener.by_class' => function () use (&$trace): object {
                return $this->recordingListener('by-class', $trace);
            },
            'listener.by_name' => static function () use (&$trace): object {
                return new class ($trace) {
                    /** @var list<string> */
                    private array $trace;

                    /**
                     * @param list<string> $trace
                     */
                    public function __construct(array &$trace)
                    {
                        $this->trace = &$trace;
                    }

                    public function handlePublished(DomainEvent $event): void
                    {
                        $this->trace[] = 'by-name:' . $event->eventName();
                    }
                };
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container);
        $dispatcher->dispatch($event);

        self::assertSame(['by-class', 'by-name:question.published'], $trace);
    }

    public function testListenerExceptionIsLoggedAndDoesNotAbortRemainingListeners(): void
    {
        $trace = [];
        $errors = [];
        $logger = $this->logger($errors);
        $event = $this->domainEvent('question.published', '2026-12-07T00:00:00Z');

        $builder = new EventMapBuilder();
        $builder->listen($event::class, 'listener.failing', priority: 10);
        $builder->listen($event::class, 'listener.survivor', priority: 0);

        $built = [];
        $container = $this->container([
            'listener.failing' => static fn (): object => new class () {
                public function __invoke(object $event): void
                {
                    throw new RuntimeException('Downstream sink unavailable');
                }
            },
            'listener.survivor' => function () use (&$trace): object {
                return $this->recordingListener('survivor', $trace);
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container, $logger);
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame(['survivor'], $trace);
        self::assertCount(1, $errors);
        self::assertSame('listener.failing', $errors[0]['context']['listener']);
        self::assertSame('Downstream sink unavailable', $errors[0]['context']['message']);
    }

    public function testMissingOrUncallableListenerServiceIsLoggedAndSkipped(): void
    {
        $trace = [];
        $errors = [];
        $logger = $this->logger($errors);
        $event = new stdClass();

        $builder = new EventMapBuilder();
        $builder->listen(stdClass::class, 'listener.missing', priority: 20);
        $builder->listen(stdClass::class, 'listener.not_callable', priority: 10, method: 'missingMethod');
        $builder->listen(stdClass::class, 'listener.ok', priority: 0);

        $built = [];
        $container = $this->container([
            'listener.not_callable' => static fn (): object => new stdClass(),
            'listener.ok' => function () use (&$trace): object {
                return $this->recordingListener('ok', $trace);
            },
        ], $built);

        $dispatcher = new CompiledEventDispatcher($builder->compile(), $container, $logger);
        $dispatcher->dispatch($event);

        self::assertSame(['ok'], $trace);
        self::assertCount(2, $errors);
        self::assertSame('listener.missing', $errors[0]['context']['listener']);
        self::assertSame('listener.not_callable', $errors[1]['context']['listener']);
    }

    public function testUnregisteredEventReturnsSameInstanceCleanly(): void
    {
        $built = [];
        $container = $this->container([], $built);
        $dispatcher = new CompiledEventDispatcher([], $container);
        $event = new stdClass();

        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame([], $built);
    }

    public function testBuilderCompilesDeterministically(): void
    {
        $first = new EventMapBuilder();
        $first->listen(stdClass::class, 'b', priority: 1);
        $first->listen('question.published', 'a', priority: 5);

        $second = new EventMapBuilder();
        $second->listen('question.published', 'a', priority: 5);
        $second->listen(stdClass::class, 'b', priority: 1);

        self::assertSame($first->compile(), $second->compile());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidDefinitions(): iterable
    {
        yield 'empty event key' => ['', 'listener.a', '__invoke'];
        yield 'whitespace event key' => ['   ', 'listener.a', '__invoke'];
        yield 'empty service id' => [stdClass::class, '', '__invoke'];
        yield 'empty method' => [stdClass::class, 'listener.a', ''];
    }

    #[DataProvider('invalidDefinitions')]
    public function testListenerDefinitionRejectsBlankFields(
        string $eventKey,
        string $serviceId,
        string $method,
    ): void {
        $this->expectException(InvalidArgumentException::class);

        new ListenerDefinition($eventKey, $serviceId, 0, $method);
    }

    private function domainEvent(string $name, string $timestamp): DomainEvent
    {
        return new readonly class ($name, $timestamp) implements DomainEvent {
            public function __construct(
                private string $name,
                private string $timestamp,
            ) {
            }

            public function eventName(): string
            {
                return $this->name;
            }

            public function occurredAt(): string
            {
                return $this->timestamp;
            }
        };
    }

    private function stoppableEvent(bool &$stopped): StoppableEvent
    {
        return new class ($stopped) implements StoppableEvent {
            private bool $stopped;

            public function __construct(bool &$stopped)
            {
                $this->stopped = &$stopped;
            }

            public function isPropagationStopped(): bool
            {
                return $this->stopped;
            }
        };
    }

    /**
     * @param list<string> $trace
     */
    private function recordingListener(string $label, array &$trace): object
    {
        return new class ($label, $trace) {
            /** @var list<string> */
            private array $trace;

            /**
             * @param list<string> $trace
             */
            public function __construct(
                private readonly string $label,
                array &$trace,
            ) {
                $this->trace = &$trace;
            }

            public function __invoke(object $event): void
            {
                $this->trace[] = $this->label;
            }
        };
    }

    /**
     * @param array<string, callable(): mixed> $factories
     * @param list<string>                     $built
     */
    private function container(array $factories, array &$built): Container
    {
        return new class ($factories, $built) implements Container {
            /** @var list<string> */
            private array $built;

            /**
             * @param array<string, callable(): mixed> $factories
             * @param list<string>                     $built
             */
            public function __construct(
                private readonly array $factories,
                array &$built,
            ) {
                $this->built = &$built;
            }

            public function get(string $id): mixed
            {
                if (!array_key_exists($id, $this->factories)) {
                    throw new RuntimeException(sprintf('Service "%s" is not registered.', $id));
                }

                $this->built[] = $id;

                return ($this->factories[$id])();
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->factories);
            }
        };
    }

    /**
     * @param list<array{message: string, context: array<string, mixed>}> $errors
     */
    private function logger(array &$errors): Logger
    {
        return new class ($errors) implements Logger {
            /** @var list<array{message: string, context: array<string, mixed>}> */
            private array $errors;

            /**
             * @param list<array{message: string, context: array<string, mixed>}> $errors
             */
            public function __construct(array &$errors)
            {
                $this->errors = &$errors;
            }

            public function log(string $level, string $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->error($message, $context);
                }
            }

            public function info(string $message, array $context = []): void
            {
            }

            public function warning(string $message, array $context = []): void
            {
            }

            public function error(string $message, array $context = []): void
            {
                $this->errors[] = ['message' => $message, 'context' => $context];
            }

            public function critical(string $message, array $context = []): void
            {
            }
        };
    }
}
