<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\RouteMatch;
use QuestionAnswer\Contracts\Http\Router;

/**
 * The compiled route table: literal paths are array lookups, parameters are pre-built regexes.
 *
 * Compilation happens once, when the table is built at deploy time (ADR 0004 D2). The request
 * path never builds a regex, never scans a controller and never re-matches a method mismatch:
 * `allowedMethods()` answers from the same structures `match()` uses.
 *
 * Parameter types are declared in the path, e.g. `/questions/{id:int}`:
 *
 * - `int` → digits, cast to `int`
 * - `slug` → lower-case letters, digits and hyphens
 * - `locale` → a BCP 47 language tag in its common forms
 * - `any` (and the default) → one path segment, left as a string
 *
 * A route pattern is validated when the table is built, so a typo is a deploy failure rather
 * than a route that silently never matches.
 */
final class CompiledRouter implements Router
{
    /**
     * @var array<string, array<string, array{name: string, handler: string, group: string, queryBudget: int, cacheable: bool}>>
     */
    private array $static = [];

    /**
     * @var list<array{regex: string, shape: string, params: list<array{name: string, cast: string}>, routes: array<string, array{name: string, handler: string, group: string, queryBudget: int, cacheable: bool}>}>
     */
    private array $dynamic = [];

    /**
     * @var array<string, string>
     */
    private const CONSTRAINTS = [
        'int' => '\d+',
        'slug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'locale' => '[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-(?:[A-Z]{2}|\d{3}))?',
        'any' => '[^/]+',
    ];

    private function __construct()
    {
    }

    /**
     * Build the table from declarative routes. This is the only place patterns are parsed.
     *
     * @param list<array{methods: list<string>, path: string, name: string, handler: string, group?: string, queryBudget?: int, cacheable?: bool}> $routes
     *
     * @throws InvalidArgumentException When a path is malformed or a route is declared twice.
     */
    public static function fromRoutes(array $routes): self
    {
        $router = new self();

        foreach ($routes as $route) {
            $path = self::normalizePath($route['path']);
            $methods = array_map(strtoupper(...), $route['methods']);

            if ($methods === []) {
                throw new InvalidArgumentException(
                    sprintf('Route "%s" declares no HTTP method.', $route['name'])
                );
            }

            $definition = [
                'name' => $route['name'],
                'handler' => $route['handler'],
                'group' => $route['group'] ?? 'web',
                'queryBudget' => $route['queryBudget'] ?? 8,
                'cacheable' => $route['cacheable'] ?? false,
            ];

            if (!str_contains($path, '{')) {
                foreach ($methods as $method) {
                    $router->assertNotDuplicated($method, $path, $route['name']);
                    $router->static[$path][$method] = $definition;
                }

                continue;
            }

            $router->addDynamic($path, $methods, $definition);
        }

        return $router;
    }

    public function match(string $method, string $path): ?RouteMatch
    {
        $method = strtoupper($method);
        $path = self::normalizePath($path);

        $definition = $this->lookup($this->static[$path] ?? [], $method);

        if ($definition !== null) {
            return $this->toMatch($definition, [], $path);
        }

        foreach ($this->dynamic as $compiled) {
            if (preg_match($compiled['regex'], $path, $matches) !== 1) {
                continue;
            }

            $definition = $this->lookup($compiled['routes'], $method);

            if ($definition === null) {
                continue;
            }

            $parameters = [];

            foreach ($compiled['params'] as $parameter) {
                $raw = $matches[$parameter['name']] ?? '';
                $parameters[$parameter['name']] = $parameter['cast'] === 'int' ? (int) $raw : $raw;
            }

            return $this->toMatch($definition, $parameters, $path);
        }

        return null;
    }

    public function allowedMethods(string $path): array
    {
        $path = self::normalizePath($path);
        $methods = array_keys($this->static[$path] ?? []);

        foreach ($this->dynamic as $compiled) {
            if (preg_match($compiled['regex'], $path) === 1) {
                $methods = [...$methods, ...array_keys($compiled['routes'])];
            }
        }

        if ($methods === []) {
            return [];
        }

        $methods = array_values(array_unique($methods));

        if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
            $methods[] = 'HEAD';
        }

        sort($methods);

        return $methods;
    }

    /**
     * Resolve one method from a route map, letting HEAD fall back to the GET route.
     *
     * @param array<string, array{name: string, handler: string, group: string, queryBudget: int, cacheable: bool}> $routes
     *
     * @return array{name: string, handler: string, group: string, queryBudget: int, cacheable: bool}|null
     */
    private function lookup(array $routes, string $method): ?array
    {
        if (isset($routes[$method])) {
            return $routes[$method];
        }

        if ($method === 'HEAD' && isset($routes['GET'])) {
            return $routes['GET'];
        }

        return null;
    }

    /**
     * @param array{name: string, handler: string, group: string, queryBudget: int, cacheable: bool} $definition
     * @param array<string, string|int>                                                               $parameters
     */
    private function toMatch(array $definition, array $parameters, string $path): RouteMatch
    {
        return new RouteMatch(
            name: $definition['name'],
            handler: $definition['handler'],
            parameters: $parameters,
            group: $definition['group'],
            queryBudget: $definition['queryBudget'],
            cacheable: $definition['cacheable'],
        );
    }

    /**
     * @param list<string>                                                                            $methods
     * @param array{name: string, handler: string, group: string, queryBudget: int, cacheable: bool} $definition
     */
    private function addDynamic(string $path, array $methods, array $definition): void
    {
        $regex = '';
        $shape = '';
        $parameters = [];
        $seen = [];

        foreach (explode('/', trim($path, '/')) as $segment) {
            $regex .= '/';

            if (preg_match('/^\{([A-Za-z_]\w*)(?::([a-z]+))?\}$/', $segment, $matches) !== 1) {
                $regex .= preg_quote($segment, '#');
                $shape .= '/' . $segment;

                continue;
            }

            $name = $matches[1];
            $type = $matches[2] ?? 'any';

            if (isset($seen[$name])) {
                throw new InvalidArgumentException(
                    sprintf('Route "%s" declares the parameter "%s" twice.', $definition['name'], $name)
                );
            }

            if (!isset(self::CONSTRAINTS[$type])) {
                throw new InvalidArgumentException(sprintf(
                    'Route "%s" uses the unknown parameter type "%s".',
                    $definition['name'],
                    $type
                ));
            }

            $seen[$name] = true;
            $parameters[] = ['name' => $name, 'cast' => $type];
            $regex .= '(?P<' . $name . '>' . self::CONSTRAINTS[$type] . ')';

            // The shape ignores the parameter name, so /questions/{id:int} and
            // /questions/{post:int} are recognised as the same route.
            $shape .= '/{' . $type . '}';
        }

        $compiled = [
            'regex' => '#^' . $regex . '$#',
            'shape' => $shape,
            'params' => $parameters,
            'routes' => [],
        ];

        foreach ($methods as $method) {
            $compiled['routes'][$method] = $definition;
        }

        foreach ($this->dynamic as $existing) {
            if ($existing['shape'] === $compiled['shape'] && array_intersect_key($existing['routes'], $compiled['routes']) !== []) {
                throw new InvalidArgumentException(
                    sprintf('Route "%s" duplicates an existing method and path.', $definition['name'])
                );
            }
        }

        $this->dynamic[] = $compiled;
    }

    private function assertNotDuplicated(string $method, string $path, string $name): void
    {
        if (isset($this->static[$path][$method])) {
            throw new InvalidArgumentException(
                sprintf('Route "%s" duplicates %s %s.', $name, $method, $path)
            );
        }
    }

    /**
     * Collapse duplicate slashes and drop a trailing slash, so /questions/ and /questions match.
     */
    private static function normalizePath(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException(sprintf('A route path must be root-relative, got "%s".', $path));
        }

        $normalized = preg_replace('#/+#', '/', $path) ?? $path;

        if ($normalized !== '/' && str_ends_with($normalized, '/')) {
            $normalized = rtrim($normalized, '/');
        }

        return $normalized === '' ? '/' : $normalized;
    }
}
