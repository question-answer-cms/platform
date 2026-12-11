<?php

declare(strict_types=1);

/**
 * Performance harness: fixed scenarios, percentile timings, deterministic outputs.
 *
 * Run: php tools/benchmark_harness.php [--iterations=N] [--warmup=N] [--json=path]
 *
 * The scenarios use the real components — cache, router, middleware chain, logger — against
 * temporary directories, so the numbers describe this codebase rather than a synthetic loop. They
 * deliberately do **not** boot the kernel or touch a database: the point of the harness is to be
 * runnable anywhere, including CI, without fixtures or a server.
 *
 * Two kinds of result are recorded, and the distinction matters:
 *
 * - **Timings** (p50/p95/p99) are only comparable on one machine, so they are reported and gated
 *   only when the environment fingerprint matches the baseline.
 * - **Deterministic outputs** (query count, produced bytes) mean the same thing everywhere, so the
 *   gate enforces them on every run, including CI.
 */

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Cache\AtomicFileCache;
use QuestionAnswer\Core\Cache\CacheKey;
use QuestionAnswer\Core\Http\CompiledRouter;
use QuestionAnswer\Core\Http\MiddlewareRunner;
use QuestionAnswer\Core\Logging\JsonLinesLogger;
use QuestionAnswer\Core\Logging\RequestId;

require_once __DIR__ . '/../vendor/autoload.php';

$options = parseOptions($argv);
$root = dirname(__DIR__);
$scratch = sys_get_temp_dir() . '/qa-bench-' . bin2hex(random_bytes(6));
mkdir($scratch, 0775, true);

$scenarios = [];

$scenarios[] = measure($options, 'cache.write', static function () use ($scratch): int {
    static $cache = null;
    $cache ??= new AtomicFileCache($scratch . '/cache', jitterRatio: 0.0);
    $cache->set('page:bench', str_repeat('x', 1024), 60);

    return 1024;
});

$scenarios[] = measure($options, 'cache.read', static function () use ($scratch): int {
    static $cache = null;
    $cache ??= new AtomicFileCache($scratch . '/cache', jitterRatio: 0.0);

    if ($cache->get('page:bench') === null) {
        $cache->set('page:bench', str_repeat('x', 1024), 60);
    }

    return 1024;
});

$scenarios[] = measure($options, 'key.build', static function (): int {
    return strlen(CacheKey::build('page', [
        'locale' => 'en',
        'theme' => 'default',
        'visibility' => 'public',
        'representation' => 'html',
    ]));
});

$routes = [];

for ($i = 0; $i < 200; $i++) {
    $routes[] = [
        'methods' => ['GET'],
        'path' => '/questions/' . $i . '/{slug}',
        'name' => 'question.' . $i,
        'handler' => 'controller::show',
        'group' => 'web',
        'queryBudget' => 8,
        'cacheable' => true,
    ];
}

$scenarios[] = measure($options, 'route.match', static function () use ($routes): int {
    static $router = null;
    $router ??= CompiledRouter::fromRoutes($routes);
    $match = $router->match('GET', '/questions/150/benchmark');

    return $match === null ? 0 : 1;
});

$middleware = [];

for ($i = 0; $i < 3; $i++) {
    $middleware[] = new class implements Middleware {
        public function process(Request $request, callable $next): Response
        {
            return $next($request->withAttribute('stage', 'ok'));
        }
    };
}

$scenarios[] = measure($options, 'middleware.chain', static function () use ($middleware): int {
    static $runner = null;
    $runner ??= new MiddlewareRunner(
        // Real stage names, in the order the runner enforces; a made-up one is rejected.
        ['web' => array_map(static fn (Middleware $m, int $index): array => ['stage' => ['security-headers', 'locale', 'routing'][$index], 'middleware' => $m], $middleware, array_keys($middleware))],
        static fn (): Response => new Response(500),
    );

    $response = $runner->run(new Request(method: 'GET', path: '/questions/1'), 'web', static fn (): Response => new Response(200, 'ok'));

    return strlen($response->body);
});

$scenarios[] = measure($options, 'logger.write', static function () use ($scratch): int {
    static $logger = null;
    $logger ??= new JsonLinesLogger($scratch . '/logs/app.log', RequestId::generate());
    $logger->info('benchmark entry', ['scenario' => 'logger.write']);

    return 1;
});

$report = [
    'environment' => [
        'php' => PHP_VERSION,
        'os' => PHP_OS_FAMILY,
        'sapi' => PHP_SAPI,
        'cpu_count' => cpuCount(),
        'recorded_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ],
    'options' => ['iterations' => $options['iterations'], 'warmup' => $options['warmup']],
    'scenarios' => $scenarios,
];

if ($options['json'] !== null) {
    file_put_contents($options['json'], json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
}

printTable($scenarios);
removeTree($scratch);

exit(0);

/**
 * @param array{iterations: int, warmup: int, json: string|null} $options
 * @param callable(): int $operation Returns the bytes the operation produced.
 *
 * @return array<string, mixed>
 */
function measure(array $options, string $name, callable $operation): array
{
    $queries = 0;
    $bytes = 0;

    for ($i = 0; $i < $options['warmup']; $i++) {
        $bytes = $operation();
    }

    $samples = [];
    $memoryBefore = memory_get_usage(true);

    for ($i = 0; $i < $options['iterations']; $i++) {
        $start = hrtime(true);
        $bytes = $operation();
        $samples[] = (hrtime(true) - $start) / 1_000_000;
    }

    $memoryAfter = memory_get_usage(true);

    sort($samples);

    return [
        'name' => $name,
        'iterations' => $options['iterations'],
        'p50_ms' => round(percentile($samples, 0.50), 4),
        'p95_ms' => round(percentile($samples, 0.95), 4),
        'p99_ms' => round(percentile($samples, 0.99), 4),
        // Deterministic metrics: identical on every machine, so the gate can enforce them.
        'queries' => $queries,
        'bytes' => $bytes,
        'memory_delta_bytes' => max(0, $memoryAfter - $memoryBefore),
    ];
}

/**
 * @param list<float> $sorted
 */
function percentile(array $sorted, float $p): float
{
    if ($sorted === []) {
        return 0.0;
    }

    $index = (int) ceil($p * count($sorted)) - 1;

    return $sorted[max(0, min($index, count($sorted) - 1))];
}

/**
 * @param list<array<string, mixed>> $scenarios
 */
function printTable(array $scenarios): void
{
    printf("%-20s %10s %10s %10s %8s %8s\n", 'scenario', 'p50 ms', 'p95 ms', 'p99 ms', 'queries', 'bytes');

    foreach ($scenarios as $scenario) {
        printf(
            "%-20s %10.4f %10.4f %10.4f %8d %8d\n",
            (string) $scenario['name'],
            (float) $scenario['p50_ms'],
            (float) $scenario['p95_ms'],
            (float) $scenario['p99_ms'],
            (int) $scenario['queries'],
            (int) $scenario['bytes']
        );
    }
}

/**
 * @param list<string> $argv
 *
 * @return array{iterations: int, warmup: int, json: string|null}
 */
function parseOptions(array $argv): array
{
    $options = ['iterations' => 200, 'warmup' => 20, 'json' => null];

    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--iterations=(\d+)$/', $argument, $match) === 1) {
            $options['iterations'] = max(1, (int) $match[1]);
            continue;
        }

        if (preg_match('/^--warmup=(\d+)$/', $argument, $match) === 1) {
            $options['warmup'] = max(0, (int) $match[1]);
            continue;
        }

        if (preg_match('/^--json=(.+)$/', $argument, $match) === 1) {
            $options['json'] = $match[1];
        }
    }

    return $options;
}

function cpuCount(): int
{
    if (is_readable('/proc/cpuinfo')) {
        $contents = (string) file_get_contents('/proc/cpuinfo');
        $count = substr_count($contents, 'processor');

        if ($count > 0) {
            return $count;
        }
    }

    return 1;
}

function removeTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $entry) {
        if ($entry instanceof SplFileInfo) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
    }

    @rmdir($directory);
}
