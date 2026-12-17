<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Container\Container;
use RuntimeException;

/**
 * Dispatches events strictly lazily from compiled events.php listener maps (PERF-008).
 *
 * Listener services are NEVER instantiated at boot or when unrelated events fire — only
 * when their exact subscribed event is dispatched.
 */
final class LazyExtensionEventDispatcher
{
    /** @var list<string> */
    private array $instantiated = [];

    /**
     * @param array<string, list<array{owner: string, service: string, priority: int}>> $compiledListeners
     */
    public function __construct(
        private readonly array $compiledListeners,
        private readonly Container $container,
    ) {
    }

    /**
     * Dispatch $eventName to lazily resolved listeners in priority order.
     *
     * @return list<string> Ordered list of listener service IDs invoked.
     */
    public function dispatch(string $eventName, object $event): array
    {
        $bindings = $this->compiledListeners[$eventName] ?? [];
        $invoked = [];

        foreach ($bindings as $binding) {
            $serviceId = $binding['service'];
            $listener = $this->container->get($serviceId);
            $this->instantiated[] = $serviceId;

            if (!is_callable($listener)) {
                throw new RuntimeException(sprintf('Listener service "%s" is not callable.', $serviceId));
            }

            $listener($event);
            $invoked[] = $serviceId;
        }

        return $invoked;
    }

    /**
     * @return list<string>
     */
    public function instantiatedServices(): array
    {
        return $this->instantiated;
    }
}
