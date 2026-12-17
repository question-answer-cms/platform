<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Container\ServiceDefinition;

/**
 * Immutable build-time registry of compiled services, routes, and PSR-14 listeners (EXT-003).
 */
final readonly class CompiledExtensionRegistry
{
    /**
     * @param array<string, ServiceDefinition>                                                  $services
     * @param array<string, string>                                                             $aliases
     * @param array<string, list<array{extensionId: string, definition: ServiceDefinition}>>    $decorations
     * @param list<array{owner: string, name: string, method: string, path: string, handler: string, group?: string, queryBudget?: int, cacheable?: bool}> $routes
     * @param array<string, list<array{owner: string, service: string, priority: int}>>         $listeners
     */
    public function __construct(
        public array $services,
        public array $aliases,
        public array $decorations,
        public array $routes,
        public array $listeners,
    ) {
    }
}
