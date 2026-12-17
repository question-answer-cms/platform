<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * Dependency graph validator and cycle detector for extension lifecycle transitions (EXT-002).
 */
final class DependencyResolver
{
    /**
     * Detect any dependency cycle in the provided manifest map.
     *
     * @param array<string, ExtensionManifest> $manifests
     *
     * @return list<string>|null The ordered cycle path if found, or null when acyclic.
     */
    public function detectCycle(array $manifests): ?array
    {
        // 0 = unvisited, 1 = visiting (on stack), 2 = visited
        $state = [];
        $stack = [];

        foreach (array_keys($manifests) as $id) {
            if (($state[$id] ?? 0) === 0) {
                $cycle = $this->dfs($id, $manifests, $state, $stack);
                if ($cycle !== null) {
                    return $cycle;
                }
            }
        }

        return null;
    }

    /**
     * Assert all dependencies of $target are satisfied and introduce no cycle.
     *
     * @param array<string, ExtensionRecord> $records
     *
     * @throws LifecycleRejected
     */
    public function assertSatisfied(
        ExtensionManifest $target,
        array $records,
        bool $requireActiveDependencies,
    ): void {
        foreach ($target->dependencies as $depId => $constraint) {
            if (!isset($records[$depId])) {
                throw LifecycleRejected::because(
                    LifecycleRejected::REASON_MISSING_DEPENDENCY,
                    sprintf('"%s" requires missing extension "%s" (%s)', $target->id, $depId, $constraint)
                );
            }

            $depRecord = $records[$depId];

            if ($requireActiveDependencies && !$depRecord->isActive()) {
                throw LifecycleRejected::because(
                    LifecycleRejected::REASON_MISSING_DEPENDENCY,
                    sprintf('"%s" requires "%s" to be active first', $target->id, $depId)
                );
            }

            if (!VersionConstraint::matches($depRecord->manifest->version, $constraint)) {
                throw LifecycleRejected::because(
                    LifecycleRejected::REASON_INCOMPATIBLE_DEPENDENCY,
                    sprintf(
                        '"%s" requires "%s" (%s), installed version is "%s"',
                        $target->id,
                        $depId,
                        $constraint,
                        $depRecord->manifest->version
                    )
                );
            }
        }

        $graph = [];
        foreach ($records as $id => $record) {
            $graph[$id] = $record->manifest;
        }
        $graph[$target->id] = $target;

        $cycle = $this->detectCycle($graph);
        if ($cycle !== null) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_DEPENDENCY_CYCLE,
                sprintf('dependency cycle detected: %s', implode(' -> ', $cycle))
            );
        }
    }

    /**
     * Return IDs of extensions that depend on $extensionId.
     *
     * @param array<string, ExtensionRecord> $records
     *
     * @return list<string>
     */
    public function findDependents(string $extensionId, array $records, bool $activeOnly): array
    {
        $dependents = [];

        foreach ($records as $id => $record) {
            if ($id === $extensionId) {
                continue;
            }

            if ($activeOnly && !$record->isActive()) {
                continue;
            }

            if (array_key_exists($extensionId, $record->manifest->dependencies)) {
                $dependents[] = $id;
            }
        }

        sort($dependents);

        return $dependents;
    }

    /**
     * Return IDs of extensions whose dependency constraint on $updated->id would break.
     *
     * @param array<string, ExtensionRecord> $records
     *
     * @return list<string>
     */
    public function findIncompatibleDependents(ExtensionManifest $updated, array $records): array
    {
        $broken = [];

        foreach ($records as $id => $record) {
            if ($id === $updated->id) {
                continue;
            }

            $constraint = $record->manifest->dependencies[$updated->id] ?? null;
            if ($constraint !== null && !VersionConstraint::matches($updated->version, $constraint)) {
                $broken[] = $id;
            }
        }

        sort($broken);

        return $broken;
    }

    /**
     * @param array<string, ExtensionManifest> $manifests
     * @param array<string, int>               $state
     * @param list<string>                     $stack
     *
     * @return list<string>|null
     */
    private function dfs(string $node, array $manifests, array &$state, array &$stack): ?array
    {
        $state[$node] = 1;
        $stack[] = $node;

        $manifest = $manifests[$node] ?? null;
        if ($manifest !== null) {
            foreach (array_keys($manifest->dependencies) as $dep) {
                if (!isset($manifests[$dep])) {
                    continue;
                }

                $depState = $state[$dep] ?? 0;
                if ($depState === 1) {
                    $idx = array_search($dep, $stack, true);
                    $cycle = $idx === false ? [$dep, $dep] : array_merge(array_slice($stack, $idx), [$dep]);

                    return $cycle;
                }

                if ($depState === 0) {
                    $cycle = $this->dfs($dep, $manifests, $state, $stack);
                    if ($cycle !== null) {
                        return $cycle;
                    }
                }
            }
        }

        array_pop($stack);
        $state[$node] = 2;

        return null;
    }
}
