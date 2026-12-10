<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Module;

use QuestionAnswer\Contracts\Container\ServiceDefinition;
use QuestionAnswer\Contracts\Extension\ModuleInterface;
use QuestionAnswer\Core\Container\ServiceDefinitionBuilder;

/**
 * Collects core modules and extensions and compiles them into one declarative graph.
 *
 * Everything happens at build time: modules are added explicitly (never discovered by
 * scanning a directory), their `registerServices()` is called once, and their routes,
 * listeners, templates and migrations are merged. The merge is where cross-module defects
 * become build failures rather than production surprises:
 *
 * - **Duplicate module IDs** — two modules claiming one identity would make every later
 *   lookup ambiguous, so the second add is rejected.
 * - **Route clashes** — two modules claiming the same method and path is a silent override,
 *   so the compile fails and names both modules.
 * - **Missing services** — a route handler or event listener that names a service id nobody
 *   registered would fail at the first request, so it fails the build instead.
 *
 * `safe_mode.lock` compiles core modules only. That is the recovery path for a faulting
 * extension: the operator creates the lock, recompiles, and the site comes back without it.
 */
final class ModuleRegistry
{
    private const CORE_PREFIX = 'core/';

    /**
     * @var array<string, ModuleInterface>
     */
    private array $modules = [];

    public function __construct(
        private readonly ServiceDefinitionBuilder $services = new ServiceDefinitionBuilder(),
    ) {
    }

    /**
     * Add a module or extension. Core modules and extensions use the same contract.
     *
     * @throws ModuleBuildFailed When the id is empty or already registered.
     */
    public function add(ModuleInterface $module): void
    {
        $id = $module->id();

        if ($id === '') {
            throw new ModuleBuildFailed('A module must declare a non-empty id.');
        }

        if (isset($this->modules[$id])) {
            throw new ModuleBuildFailed(sprintf(
                'Module "%s" is registered twice; module ids must be unique.',
                $id
            ));
        }

        $this->modules[$id] = $module;
    }

    /**
     * @param iterable<ModuleInterface> $modules
     */
    public function addAll(iterable $modules): void
    {
        foreach ($modules as $module) {
            $this->add($module);
        }
    }

    /**
     * Merge the registered modules into one compiled graph.
     *
     * @param bool $safeMode When true, only `core/` modules are compiled.
     *
     * @throws ModuleBuildFailed On a route clash or a reference to an unregistered service.
     */
    public function compile(bool $safeMode = false): CompiledModules
    {
        $moduleIds = [];
        $routes = [];
        $listeners = [];
        $templateNamespaces = [];
        $templateSlots = [];
        $migrations = [];
        $routeOwners = [];

        foreach ($this->modules as $id => $module) {
            if ($safeMode && !str_starts_with($id, self::CORE_PREFIX)) {
                continue;
            }

            $moduleIds[] = $id;
            $module->registerServices($this->services);

            foreach ($module->routes() as $route) {
                $method = strtoupper($route['method']);
                $path = self::normalizePath($route['path']);
                $clashKey = $method . ' ' . $path;

                if (isset($routeOwners[$clashKey])) {
                    throw new ModuleBuildFailed(sprintf(
                        'Route clash: %s %s is claimed by both "%s" and "%s".',
                        $method,
                        $path,
                        $routeOwners[$clashKey],
                        $id
                    ));
                }

                $routeOwners[$clashKey] = $id;

                $routes[] = [
                    'name' => $route['name'],
                    'method' => $method,
                    'path' => $path,
                    'handler' => $route['handler'],
                    'group' => $route['group'] ?? 'web',
                    'queryBudget' => $route['queryBudget'] ?? 8,
                    'cacheable' => $route['cacheable'] ?? false,
                    'module' => $id,
                ];
            }

            foreach ($module->eventListeners() as $event => $bindings) {
                foreach ($bindings as $binding) {
                    $listeners[$event][] = ['service' => $binding['service'], 'priority' => $binding['priority']];
                }
            }

            foreach ($module->templateNamespaces() as $namespace => $directory) {
                $templateNamespaces[$namespace] = $directory;
            }

            foreach ($module->templateSlots() as $slot => $entries) {
                foreach ($entries as $entry) {
                    $templateSlots[$slot][] = ['template' => $entry['template'], 'priority' => $entry['priority']];
                }
            }

            foreach ($module->migrations() as $migration) {
                $migrations[] = $migration;
            }
        }

        $this->assertReferencesResolve($routes, $listeners);

        return new CompiledModules(
            moduleIds: $moduleIds,
            services: $this->services->definitions(),
            routes: $routes,
            listeners: $listeners,
            templateNamespaces: $templateNamespaces,
            templateSlots: $templateSlots,
            migrations: $migrations,
        );
    }

    /**
     * @return list<string>
     */
    public function moduleIds(): array
    {
        return array_keys($this->modules);
    }

    /**
     * Whether the recovery lock exists. Kept here so the caller does not have to remember
     * which file the framework looks at.
     */
    public static function isSafeMode(string $lockPath): bool
    {
        return is_file($lockPath);
    }

    /**
     * @param list<array{name: string, method: string, path: string, handler: string, group: string, queryBudget: int, cacheable: bool, module: string}> $routes
     * @param array<string, list<array{service: string, priority: int}>>                                                                               $listeners
     */
    private function assertReferencesResolve(array $routes, array $listeners): void
    {
        $definitions = $this->services->definitions();
        $aliases = $this->services->aliases();

        foreach ($routes as $route) {
            // "Service::method" is a class handler; a bare handler is a service id.
            if (str_contains($route['handler'], '::')) {
                continue;
            }

            $this->assertServiceExists($route['handler'], $definitions, $aliases, sprintf(
                'Route "%s" in module "%s"',
                $route['name'],
                $route['module']
            ));
        }

        foreach ($listeners as $event => $bindings) {
            foreach ($bindings as $binding) {
                $this->assertServiceExists($binding['service'], $definitions, $aliases, sprintf(
                    'Listener for event "%s"',
                    (string) $event
                ));
            }
        }
    }

    /**
     * @param array<string, ServiceDefinition> $definitions
     * @param array<string, string>            $aliases
     */
    private function assertServiceExists(string $service, array $definitions, array $aliases, string $context): void
    {
        if (isset($definitions[$service]) || isset($aliases[$service])) {
            return;
        }

        throw new ModuleBuildFailed(sprintf(
            '%s references the service "%s", which no module registered.',
            $context,
            $service
        ));
    }

    private static function normalizePath(string $path): string
    {
        $normalized = preg_replace('#/+#', '/', $path) ?? $path;

        if ($normalized !== '/' && str_ends_with($normalized, '/')) {
            $normalized = rtrim($normalized, '/');
        }

        return $normalized === '' ? '/' : $normalized;
    }
}
