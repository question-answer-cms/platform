<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Module;

use QuestionAnswer\Contracts\Container\ServiceDefinition;

/**
 * The merged output of one module-registration pass.
 *
 * This is the value the artifact compiler writes: services for the container, routes for
 * the route table, listeners for the dispatcher, template namespaces and slots for the
 * template build, and migrations in declared order. It is produced only by
 * `ModuleRegistry::compile()`, which is what guarantees the cross-module checks have run.
 */
final readonly class CompiledModules
{
    /**
     * @param list<string>                                                        $moduleIds
     * @param array<string, ServiceDefinition>                                    $services
     * @param list<array{name: string, method: string, path: string, handler: string, group: string, queryBudget: int, cacheable: bool, module: string}> $routes
     * @param array<string, list<array{service: string, priority: int}>>          $listeners
     * @param array<string, string>                                               $templateNamespaces
     * @param array<string, list<array{template: string, priority: int}>>         $templateSlots
     * @param list<class-string>                                                  $migrations
     */
    public function __construct(
        public array $moduleIds,
        public array $services,
        public array $routes,
        public array $listeners,
        public array $templateNamespaces,
        public array $templateSlots,
        public array $migrations,
    ) {
    }
}
