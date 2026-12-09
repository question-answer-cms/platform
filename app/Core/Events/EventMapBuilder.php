<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Events;

/**
 * Build-time compiler that produces the deterministic event-to-listener map.
 *
 * Sorts listeners once at build/deploy time by descending priority with FIFO
 * tie-breaking so request-time dispatch performs zero sorting and zero
 * reflection (ADR 0004 D2). Output is plain arrays suitable for var_export()
 * into storage/compiled/events.php.
 */
final class EventMapBuilder
{
    /**
     * @var array<string, list<array{service: string, method: string, priority: int, order: int}>>
     */
    private array $entries = [];

    private int $sequence = 0;

    public function listen(
        string $eventKey,
        string $serviceId,
        int $priority = 0,
        string $method = '__invoke',
    ): void {
        $this->register(new ListenerDefinition($eventKey, $serviceId, $priority, $method));
    }

    public function register(ListenerDefinition $definition): void
    {
        $this->entries[$definition->eventKey][] = [
            'service' => $definition->serviceId,
            'method' => $definition->method,
            'priority' => $definition->priority,
            'order' => $this->sequence++,
        ];
    }

    /**
     * Compile the deterministic, priority-ordered map consumed by CompiledEventDispatcher.
     *
     * @return array<string, list<array{service: string, method: string}>>
     */
    public function compile(): array
    {
        $compiled = [];

        foreach ($this->entries as $eventKey => $listeners) {
            usort(
                $listeners,
                static function (array $left, array $right): int {
                    $byPriority = $right['priority'] <=> $left['priority'];

                    return $byPriority !== 0 ? $byPriority : $left['order'] <=> $right['order'];
                }
            );

            $compiled[$eventKey] = array_map(
                static fn (array $entry): array => [
                    'service' => $entry['service'],
                    'method' => $entry['method'],
                ],
                $listeners
            );
        }

        ksort($compiled);

        return $compiled;
    }
}
