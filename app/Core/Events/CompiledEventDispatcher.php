<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Events;

use QuestionAnswer\Contracts\Container\Container;
use QuestionAnswer\Contracts\Events\DomainEvent;
use QuestionAnswer\Contracts\Events\EventDispatcher;
use QuestionAnswer\Contracts\Logging\Logger;
use RuntimeException;
use Throwable;

/**
 * PSR-14-aligned event dispatcher backed by a pre-compiled listener map.
 *
 * Listeners are resolved from the compiled container only when their event
 * actually fires and only while propagation has not been stopped. Per ADR 0004
 * (Events\EventDispatcher contract), dispatch() returns the same event object
 * and logs listener failures rather than letting them abort dispatch.
 */
final class CompiledEventDispatcher implements EventDispatcher
{
    /**
     * @param array<string, list<array{service: string, method: string}>> $compiledMap
     */
    public function __construct(
        private readonly array $compiledMap,
        private readonly Container $container,
        private readonly ?Logger $logger = null,
    ) {
    }

    /**
     * @template T of object
     * @param T $event
     *
     * @return T
     */
    public function dispatch(object $event): object
    {
        if ($event instanceof StoppableEvent && $event->isPropagationStopped()) {
            return $event;
        }

        foreach ($this->resolveListeners($event) as $entry) {
            if ($event instanceof StoppableEvent && $event->isPropagationStopped()) {
                break;
            }

            $this->invokeListener($entry['service'], $entry['method'], $event);
        }

        return $event;
    }

    /**
     * @return list<array{service: string, method: string}>
     */
    private function resolveListeners(object $event): array
    {
        $classKey = $event::class;
        $listeners = $this->compiledMap[$classKey] ?? [];

        if ($event instanceof DomainEvent) {
            $nameKey = $event->eventName();

            if ($nameKey !== $classKey && isset($this->compiledMap[$nameKey])) {
                $listeners = array_merge($listeners, $this->compiledMap[$nameKey]);
            }
        }

        return $listeners;
    }

    private function invokeListener(string $serviceId, string $method, object $event): void
    {
        try {
            $listener = $this->container->get($serviceId);

            if (!is_object($listener)) {
                throw new RuntimeException(
                    sprintf('Event listener service "%s" must resolve to an object.', $serviceId)
                );
            }

            $callable = [$listener, $method];

            if (!is_callable($callable)) {
                throw new RuntimeException(
                    sprintf('Event listener "%s::%s" is not callable.', $listener::class, $method)
                );
            }

            $callable($event);
        } catch (Throwable $exception) {
            $this->logger?->error('Event listener failed.', [
                'event' => $event::class,
                'listener' => $serviceId,
                'method' => $method,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
