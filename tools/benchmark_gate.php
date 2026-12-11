<?php

declare(strict_types=1);

/**
 * CLI: compare a benchmark run against the committed baseline.
 *
 * Usage:
 *   php tools/benchmark_gate.php --baseline=benchmarks/baseline.json --current=/tmp/run.json
 *   php tools/benchmark_gate.php ... --timings            # also compare p95 on a matching host
 *
 * Exit codes: 0 pass, 1 regression, 2 usage error.
 *
 * CI runs this without `--timings`: the deterministic metrics are the ones that mean the same
 * thing on a runner as on a developer machine.
 */

require_once __DIR__ . '/BenchmarkGate.php';

$options = ['baseline' => null, 'current' => null, 'timings' => false, 'timing-tolerance' => 0.5, 'bytes-tolerance' => 0.05];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--baseline=(.+)$/', $argument, $match) === 1) {
        $options['baseline'] = $match[1];
        continue;
    }

    if (preg_match('/^--current=(.+)$/', $argument, $match) === 1) {
        $options['current'] = $match[1];
        continue;
    }

    if (preg_match('/^--timing-tolerance=([0-9.]+)$/', $argument, $match) === 1) {
        $options['timing-tolerance'] = (float) $match[1];
        continue;
    }

    if (preg_match('/^--bytes-tolerance=([0-9.]+)$/', $argument, $match) === 1) {
        $options['bytes-tolerance'] = (float) $match[1];
        continue;
    }

    if ($argument === '--timings') {
        $options['timings'] = true;
    }
}

if ($options['baseline'] === null || $options['current'] === null) {
    fwrite(STDERR, "Usage: php tools/benchmark_gate.php --baseline=FILE --current=FILE [--timings]\n");
    exit(2);
}

$baseline = readReport($options['baseline']);
$current = readReport($options['current']);

if ($baseline === null || $current === null) {
    exit(2);
}

$gate = new BenchmarkGate($options['timing-tolerance'], $options['bytes-tolerance']);
$result = $gate->compare($baseline, $current, $options['timings']);

foreach ($result['notes'] as $note) {
    fwrite(STDOUT, 'note: ' . $note . "\n");
}

if ($result['passed']) {
    fwrite(STDOUT, "benchmark gate: passed\n");
    exit(0);
}

foreach ($result['failures'] as $failure) {
    fwrite(STDERR, 'regression: ' . $failure . "\n");
}

fwrite(STDERR, "benchmark gate: failed\n");
exit(1);

/**
 * @return array<string, mixed>|null
 */
function readReport(string $path): ?array
{
    if (!is_file($path)) {
        fwrite(STDERR, 'missing report: ' . $path . "\n");

        return null;
    }

    /** @var mixed $decoded */
    $decoded = json_decode((string) file_get_contents($path), true, 64);

    if (!is_array($decoded)) {
        fwrite(STDERR, 'invalid JSON: ' . $path . "\n");

        return null;
    }

    return $decoded;
}
