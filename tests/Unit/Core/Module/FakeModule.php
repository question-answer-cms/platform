<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Module;

use QuestionAnswer\Contracts\Container\ContainerBuilder;
use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Contracts\Extension\ModuleInterface;

/**
 * A declarative module double: every contribution is passed in, nothing is inferred.
 */
final class FakeModule implements ModuleInterface
{
    /**
     * @param list<array{name: string, method: string, path: string, handler: string, group?: string, queryBudget?: int, cacheable?: bool}> $routes
     * @param array<string, list<array{service: string, priority: int}>>                                                                     $listeners
     * @param array<string, string>                                                                                                          $templateNamespaces
     * @param array<string, list<array{template: string, priority: int}>>                                                                    $templateSlots
     * @param list<class-string>                                                                                                             $migrations
     * @param list<ServiceDefinition>                                                                                                        $services
     */
    public function __construct(
        private readonly string $identifier,
        private readonly array $routes = [],
        private readonly array $listeners = [],
        private readonly array $templateNamespaces = [],
        private readonly array $templateSlots = [],
        private readonly array $migrations = [],
        private readonly array $services = [],
    ) {
    }

    public function id(): string
    {
        return $this->identifier;
    }

    public function registerServices(ContainerBuilder $builder): void
    {
        foreach ($this->services as $definition) {
            $builder->register($definition);
        }
    }

    public function migrations(): array
    {
        return $this->migrations;
    }

    public function routes(): array
    {
        return $this->routes;
    }

    public function eventListeners(): array
    {
        return $this->listeners;
    }

    public function templateNamespaces(): array
    {
        return $this->templateNamespaces;
    }

    public function templateSlots(): array
    {
        return $this->templateSlots;
    }
}
