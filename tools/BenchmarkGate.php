<?php

declare(strict_types=1);

/**
 * Compares a benchmark run against a committed baseline.
 *
 * The gate deliberately separates two kinds of metric, because treating them the same is how
 * performance gates become flaky and get switched off:
 *
 * - **Deterministic metrics** — query count and produced bytes — mean the same thing on every
 *   machine. They are enforced on every run, including CI, with a small byte tolerance for
 *   incidental serialisation differences.
 * - **Timings** — p50/p95/p99 — are only comparable on the machine that recorded the baseline.
 *   They are enforced only when the environment fingerprint matches (PHP version, OS family, CPU
 *   count) and only when the caller asks for them.
 *
 * A timing regression on a *different* machine is not evidence of anything, and a gate that
 * pretends otherwise blocks unrelated work until somebody disables it.
 */
final class BenchmarkGate
{
    public function __construct(
        private readonly float $timingTolerance = 0.5,
        private readonly float $bytesTolerance = 0.05,
    ) {
    }

    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     *
     * @return array{passed: bool, failures: list<string>, notes: list<string>}
     */
    public function compare(array $baseline, array $current, bool $compareTimings = false): array
    {
        $failures = [];
        $notes = [];

        $baselineScenarios = $this->scenarios($baseline);
        $currentScenarios = $this->scenarios($current);

        $timingsComparable = $compareTimings && $this->environmentsMatch($baseline, $current);

        if ($compareTimings && !$timingsComparable) {
            $notes[] = 'timings not compared: the baseline was recorded in a different environment';
        }

        foreach ($baselineScenarios as $name => $baselineScenario) {
            $currentScenario = $currentScenarios[$name] ?? null;

            if ($currentScenario === null) {
                $failures[] = sprintf('%s: the scenario is missing from the current run', $name);

                continue;
            }

            $baselineQueries = (int) ($baselineScenario['queries'] ?? 0);
            $currentQueries = (int) ($currentScenario['queries'] ?? 0);

            if ($currentQueries > $baselineQueries) {
                $failures[] = sprintf(
                    '%s: query count rose from %d to %d',
                    $name,
                    $baselineQueries,
                    $currentQueries
                );
            }

            $baselineBytes = (int) ($baselineScenario['bytes'] ?? 0);
            $currentBytes = (int) ($currentScenario['bytes'] ?? 0);

            if ($baselineBytes > 0 && $currentBytes > $baselineBytes * (1 + $this->bytesTolerance)) {
                $failures[] = sprintf(
                    '%s: produced bytes rose from %d to %d (tolerance %.0f%%)',
                    $name,
                    $baselineBytes,
                    $currentBytes,
                    $this->bytesTolerance * 100
                );
            }

            if (!$timingsComparable) {
                continue;
            }

            $baselineP95 = (float) ($baselineScenario['p95_ms'] ?? 0.0);
            $currentP95 = (float) ($currentScenario['p95_ms'] ?? 0.0);

            if ($baselineP95 > 0.0 && $currentP95 > $baselineP95 * (1 + $this->timingTolerance)) {
                $failures[] = sprintf(
                    '%s: p95 rose from %.4f ms to %.4f ms (tolerance %.0f%%)',
                    $name,
                    $baselineP95,
                    $currentP95,
                    $this->timingTolerance * 100
                );
            }
        }

        return ['passed' => $failures === [], 'failures' => $failures, 'notes' => $notes];
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $report): array
    {
        $indexed = [];

        /** @var mixed $scenarios */
        $scenarios = $report['scenarios'] ?? [];

        if (!is_array($scenarios)) {
            return $indexed;
        }

        foreach ($scenarios as $scenario) {
            if (!is_array($scenario) || !isset($scenario['name']) || !is_string($scenario['name'])) {
                continue;
            }

            /** @var array<string, mixed> $scenario */
            $indexed[$scenario['name']] = $scenario;
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     */
    private function environmentsMatch(array $baseline, array $current): bool
    {
        $keys = ['php', 'os', 'cpu_count'];

        foreach ($keys as $key) {
            /** @var mixed $left */
            $left = $baseline['environment'][$key] ?? null;
            /** @var mixed $right */
            $right = $current['environment'][$key] ?? null;

            if ($left !== $right) {
                return false;
            }
        }

        return true;
    }
}
