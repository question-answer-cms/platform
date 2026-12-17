<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ModuleInterface;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Compiles core and extension ModuleInterface services, routes, and PSR-14 listeners (EXT-003).
 *
 * Enforces:
 * - Extension routes can never shadow a core route (by normalized method+path or route name).
 * - Duplicate extension routes are refused.
 * - PSR-14 event listeners are collected deterministically and ordered by priority descending.
 * - Security primitive replacements require explicit administrator confirmation via ExtensionContainerBuilder.
 */
final class ExtensionModuleRegistrar
{
    /**
     * Compile services, routes, and event listeners from core modules followed by active extensions.
     *
     * @param list<ModuleInterface>       $coreModules
     * @param list<ModuleInterface>       $extensionModules
     * @param array<string, list<string>> $confirmedSecurityReplacements
     *
     * @throws RegistrationRejected
     */
    public function compile(
        array $coreModules,
        array $extensionModules,
        array $confirmedSecurityReplacements = [],
        ?AuditLogger $audit = null,
        ?string $confirmingAdminId = null,
    ): CompiledExtensionRegistry {
        $builder = new ExtensionContainerBuilder($confirmedSecurityReplacements, $audit, $confirmingAdminId);

        $coreRouteKeys = [];
        $coreRouteNames = [];
        $extRouteKeys = [];
        $extRouteNames = [];
        $compiledRoutes = [];
        $rawListeners = [];
        $listenerSeq = 0;

        $builder->beginCoreRegistration();
        foreach ($coreModules as $module) {
            $owner = $module->id();
            $module->registerServices($builder);

            foreach ($module->routes() as $route) {
                [$method, $path, $signature] = $this->validateAndNormalizeRoute($route, $owner);
                $coreRouteKeys[$signature] = $owner;
                $coreRouteNames[$route['name']] = $owner;
                $compiledRoutes[] = array_merge($route, [
                    'owner' => $owner,
                    'method' => $method,
                    'path' => $path,
                ]);
            }

            foreach ($module->eventListeners() as $event => $bindings) {
                $this->collectListeners($rawListeners, $event, $bindings, $owner, $listenerSeq);
            }
        }

        foreach ($extensionModules as $extension) {
            $owner = $extension->id();
            $builder->beginExtensionRegistration($owner);
            $extension->registerServices($builder);

            foreach ($extension->routes() as $route) {
                [$method, $path, $signature] = $this->validateAndNormalizeRoute($route, $owner);

                if (isset($coreRouteKeys[$signature])) {
                    throw RegistrationRejected::because(
                        RegistrationRejected::REASON_CORE_ROUTE_SHADOWING,
                        sprintf(
                            'extension "%s" route "%s %s" shadows core route owned by "%s"',
                            $owner,
                            $method,
                            $path,
                            $coreRouteKeys[$signature]
                        )
                    );
                }

                if (isset($coreRouteNames[$route['name']])) {
                    throw RegistrationRejected::because(
                        RegistrationRejected::REASON_CORE_ROUTE_SHADOWING,
                        sprintf(
                            'extension "%s" route name "%s" shadows core route owned by "%s"',
                            $owner,
                            $route['name'],
                            $coreRouteNames[$route['name']]
                        )
                    );
                }

                if (isset($extRouteKeys[$signature]) || isset($extRouteNames[$route['name']])) {
                    throw RegistrationRejected::because(
                        RegistrationRejected::REASON_DUPLICATE_EXTENSION_ROUTE,
                        sprintf('extension "%s" duplicates route "%s" (%s %s)', $owner, $route['name'], $method, $path)
                    );
                }

                $extRouteKeys[$signature] = $owner;
                $extRouteNames[$route['name']] = $owner;
                $compiledRoutes[] = array_merge($route, [
                    'owner' => $owner,
                    'method' => $method,
                    'path' => $path,
                ]);
            }

            foreach ($extension->eventListeners() as $event => $bindings) {
                $this->collectListeners($rawListeners, $event, $bindings, $owner, $listenerSeq);
            }
        }

        $compiledListeners = [];
        foreach ($rawListeners as $event => $items) {
            usort(
                $items,
                static fn (array $a, array $b): int => ($b['priority'] <=> $a['priority']) ?: ($a['seq'] <=> $b['seq'])
            );

            $compiledListeners[$event] = array_map(
                static fn (array $item): array => [
                    'owner' => $item['owner'],
                    'service' => $item['service'],
                    'priority' => $item['priority'],
                ],
                $items
            );
        }

        ksort($compiledListeners);

        return new CompiledExtensionRegistry(
            services: $builder->definitions(),
            aliases: $builder->aliases(),
            decorations: $builder->decorations(),
            routes: $compiledRoutes,
            listeners: $compiledListeners,
        );
    }

    /**
     * @param array{name: string, method: string, path: string, handler: string, group?: string, queryBudget?: int, cacheable?: bool} $route
     *
     * @return array{0: string, 1: string, 2: string}
     *
     * @throws RegistrationRejected
     */
    private function validateAndNormalizeRoute(array $route, string $owner): array
    {
        $method = strtoupper(trim($route['method']));
        $path = trim($route['path']);
        $name = trim($route['name']);
        $handler = trim($route['handler']);

        if ($method === '' || $path === '' || $name === '' || $handler === '') {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_ROUTE,
                sprintf('module "%s" declared a route with empty name, method, path, or handler', $owner)
            );
        }

        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        $path = preg_replace('#/+#', '/', $path) ?? $path;
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        // Normalize parameter placeholders ({id}, {slug}, {id:\d+}) to {*} so renamed params cannot shadow core routes.
        $canonicalPath = preg_replace('/\{[^}]+\}/', '{*}', $path) ?? $path;

        return [$method, $path, $method . ' ' . $canonicalPath];
    }

    /**
     * @param array<string, list<array{owner: string, service: string, priority: int, seq: int}>> $target
     * @param list<array{service: string, priority: int}>                                         $bindings
     *
     * @throws RegistrationRejected
     */
    private function collectListeners(
        array &$target,
        string $event,
        array $bindings,
        string $owner,
        int &$seq,
    ): void {
        if (trim($event) === '') {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_LISTENER,
                sprintf('module "%s" registered a listener for an empty event name', $owner)
            );
        }

        foreach ($bindings as $binding) {
            if (trim($binding['service']) === '') {
                throw RegistrationRejected::because(
                    RegistrationRejected::REASON_INVALID_LISTENER,
                    sprintf('module "%s" registered an empty listener service for "%s"', $owner, $event)
                );
            }

            $target[$event][] = [
                'owner' => $owner,
                'service' => $binding['service'],
                'priority' => $binding['priority'],
                'seq' => $seq++,
            ];
        }
    }
}
