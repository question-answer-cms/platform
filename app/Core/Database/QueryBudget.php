<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

/**
 * Which routes may issue how many queries.
 *
 * The registry **fails closed**: a route with no declaration has no budget, and asking for one throws
 * rather than returning "unlimited". A default of unlimited is how a page acquired 300 queries in the
 * first place — nobody chose it, it simply was never bounded.
 *
 * Budgets are counted per request, not per process, because `QueryProfiler` is created per request.
 */
final class QueryBudget
{
    /**
     * @param array<string, int> $budgets Route name to the maximum number of queries.
     */
    public function __construct(
        private readonly array $budgets,
    ) {
    }

    /**
     * @throws QueryBudgetViolation When the route has not declared a budget.
     */
    public function forRoute(string $route): int
    {
        if (!array_key_exists($route, $this->budgets)) {
            throw QueryBudgetViolation::undeclared($route);
        }

        return $this->budgets[$route];
    }

    /**
     * Assert that every route the application serves has declared a budget.
     *
     * The router does not exist yet in this milestone, so this is the hook the route test will call
     * with its own route list: a new page fails its test until someone writes down what it may cost.
     *
     * @param iterable<string> $routes
     *
     * @throws QueryBudgetViolation When any route has no declaration.
     */
    public function assertAllDeclared(iterable $routes): void
    {
        foreach ($routes as $route) {
            $this->forRoute($route);
        }
    }

    /**
     * @return list<string> Declared route names, sorted.
     */
    public function routes(): array
    {
        $names = array_map(static fn (string|int $route): string => (string) $route, array_keys($this->budgets));
        sort($names);

        return $names;
    }
    /**
     * Routes served from cache: their budget is zero, and declaring them here makes that explicit
     * rather than a special case in the assertion.
     *
     * @param array<string, int> $budgets
     *
     * @return list<string>
     */
    public static function cachedRoutes(array $budgets): array
    {
        $cached = [];

        foreach ($budgets as $route => $budget) {
            if ($budget === 0) {
                $cached[] = (string) $route;
            }
        }

        return $cached;
    }
}
