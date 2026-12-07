<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Container;

use Closure;
use InvalidArgumentException;
use QuestionAnswer\Contracts\Container\Container;
use RuntimeException;

/**
 * A container compiled at deploy time into a flat map of closure factories.
 *
 * Resolution is an array lookup plus one closure call — no reflection, no class-name
 * probing, no autoload fallback. That is the whole point of compiling the container
 * (ADR 0004 D1), and it is why `has()` is cheap enough to call on a hot path.
 *
 * Three guards live here rather than in the request path:
 *
 * - **Alias cycles** are detected while walking the alias map, before any factory runs.
 * - **Service cycles** are detected while resolving, so `A -> B -> A` produces a message
 *   naming the chain instead of a stack overflow.
 * - **A step budget** caps how much work one `get()` may do, so a pathological alias
 *   chain cannot become an unbounded loop.
 *
 * ## Scope isolation
 *
 * A service id may be namespaced as `module:<name>.<service>` or `ext:<vendor>.<name>.<service>`.
 * A container created for a scope can resolve unscoped (core) services plus its own
 * namespaced services, and nothing else. A core container therefore cannot reach into a
 * module, and one module cannot reach another module's internals — the boundary the
 * architecture demands is enforced by the container rather than by convention.
 */
final class CompiledContainer implements Container
{
    /**
     * @var array<string, Closure(self): object>
     */
    private array $factories;

    /**
     * @var array<string, string>
     */
    private array $aliases;

    /**
     * @var list<string>
     */
    private array $transient;

    /**
     * @var array<string, object>
     */
    private array $instances = [];

    /**
     * @var list<string>
     */
    private array $resolving = [];

    private int $steps = 0;

    /**
     * @param string                                $scope              "core", "module:<name>" or "ext:<vendor>.<name>".
     * @param array<string, Closure(self): object>  $factories          Compiled factory per service id.
     * @param array<string, string>                 $aliases            Alias id to target id.
     * @param list<string>                          $transient          Ids that must not be shared.
     * @param int                                   $maxResolutionSteps Declared ceiling for one get().
     */
    public function __construct(
        private readonly string $scope,
        array $factories,
        array $aliases = [],
        array $transient = [],
        private readonly int $maxResolutionSteps = 8,
    ) {
        if ($this->scope === '') {
            throw new InvalidArgumentException('A container scope must not be empty.');
        }

        if ($this->maxResolutionSteps < 1) {
            throw new InvalidArgumentException('The resolution step budget must be at least 1.');
        }

        $unknown = array_diff($transient, array_keys($factories));

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Transient services must be registered: ' . implode(', ', $unknown) . '.'
            );
        }

        $this->factories = $factories;
        $this->aliases = $aliases;
        $this->transient = $transient;
    }

    public function has(string $id): bool
    {
        $walk = $this->walk($id);

        return $walk['target'] !== null && $this->isVisible($walk['target']);
    }

    public function get(string $id): mixed
    {
        // Only the outermost call starts a new resolution. A factory that calls get()
        // is continuing the same one, so resetting here would erase the very stack and
        // step count that detect a cycle — the recursion would run until memory ran out.
        if ($this->resolving === []) {
            $this->steps = 0;
        }

        return $this->resolve($id);
    }

    /**
     * How many steps the most recent get() spent, for assertions and profiling.
     */
    public function lastResolutionSteps(): int
    {
        return $this->steps;
    }

    private function resolve(string $id): object
    {
        $walk = $this->walk($id);

        if ($walk['loop']) {
            throw new RuntimeException(sprintf('Alias cycle while resolving "%s".', $id));
        }

        $target = $walk['target'];

        if ($target === null) {
            throw new RuntimeException(sprintf('No service is registered for "%s".', $id));
        }

        if (!$this->isVisible($target)) {
            throw new RuntimeException(
                sprintf('Service "%s" is not visible from the "%s" scope.', $target, $this->scope)
            );
        }

        if (isset($this->instances[$target])) {
            return $this->instances[$target];
        }

        if (in_array($target, $this->resolving, true)) {
            throw new RuntimeException(
                'Circular service dependency: ' . implode(' -> ', [...$this->resolving, $target])
            );
        }

        $this->steps += $walk['hops'] + 1;

        if ($this->steps > $this->maxResolutionSteps) {
            throw new RuntimeException(sprintf(
                'Resolution of "%s" exceeded the declared budget of %d steps.',
                $id,
                $this->maxResolutionSteps
            ));
        }

        $this->resolving[] = $target;

        try {
            $factory = $this->factories[$target];
            $service = $factory($this);
        } finally {
            array_pop($this->resolving);
        }

        if (!$this->isTransient($target)) {
            $this->instances[$target] = $service;
        }

        return $service;
    }

    /**
     * Follow the alias map to a registered service id.
     *
     * @return array{target: ?string, loop: bool, hops: int}
     */
    private function walk(string $id): array
    {
        $current = $id;
        $seen = [];
        $hops = 0;

        while (isset($this->aliases[$current])) {
            if (isset($seen[$current]) || $hops >= $this->maxResolutionSteps) {
                return ['target' => null, 'loop' => true, 'hops' => $hops];
            }

            $seen[$current] = true;
            $current = $this->aliases[$current];
            $hops++;
        }

        return [
            'target' => isset($this->factories[$current]) ? $current : null,
            'loop' => false,
            'hops' => $hops,
        ];
    }

    /**
     * Whether an id belongs to the scope this container was created for.
     *
     * Namespaced ids are resolved fail-closed: anything beginning with `module:` or
     * `ext:` that is not well formed is invisible rather than global, so a typo cannot
     * accidentally expose a service across a boundary.
     */
    private function isVisible(string $id): bool
    {
        if (str_starts_with($id, 'module:')) {
            return preg_match('/^module:([^.]+)\./', $id, $matches) === 1
                && $this->scope === 'module:' . $matches[1];
        }

        if (str_starts_with($id, 'ext:')) {
            return preg_match('/^ext:([^.]+)\.([^.]+)\./', $id, $matches) === 1
                && $this->scope === 'ext:' . $matches[1] . '.' . $matches[2];
        }

        return true;
    }

    private function isTransient(string $id): bool
    {
        return in_array($id, $this->transient, true);
    }
}
