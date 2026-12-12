<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use RuntimeException;

/**
 * Measures what the page cache is worth: p95 for the cached and uncached path of one route.
 *
 * A benchmark that only reports the cached path proves nothing — the interesting number is the
 * **ratio**, and it is only meaningful when both paths render the same sample. So the uncached path
 * calls the real renderer every iteration, the cached path calls `serve()`, and the result carries
 * both p95s plus their ratio.
 *
 * The warm-up iterations are discarded from the percentiles but not from the cache: the first
 * request is what fills it, and counting it would flatter the cached path.
 */
final class HttpCacheBenchmark
{
    public function __construct(
        private readonly L1PageCache $cache,
        private readonly HttpCacheHeaders $headers = new HttpCacheHeaders(),
    ) {
    }

    /**
     * @param callable(): string $renderer Produces the sample route's body, as the real handler would.
     *
     * @return array{iterations: int, cached_p50_ms: float, cached_p95_ms: float, uncached_p50_ms: float, uncached_p95_ms: float, speedup: float}
     */
    public function run(
        Request $request,
        string $locale,
        callable $renderer,
        int $iterations = 30,
        int $warmup = 3,
    ): array {
        if ($iterations < 1) {
            throw new RuntimeException('A benchmark needs at least one iteration.');
        }

        // Prime the cache with the real renderer, then verify the hit path answers.
        $body = $renderer();
        $this->cache->store(
            $request,
            new Response(200, $body, ['Content-Type' => 'text/html; charset=utf-8'] + $this->headers->forPublic($body, time(), 60)),
            $locale,
            60,
        );

        if ($this->cache->serve($request, $locale) === null) {
            throw new RuntimeException('The page cache did not answer a request it was just given.');
        }

        $cached = [];
        $uncached = [];

        for ($i = 0; $i < $warmup; $i++) {
            $this->cache->serve($request, $locale);
            $renderer();
        }

        for ($i = 0; $i < $iterations; $i++) {
            // Both paths measured through the same helper, so the comparison is like for like.
            $cached[] = $this->time(fn () => $this->cache->serve($request, $locale));
            $uncached[] = $this->time($renderer);
        }

        sort($cached);
        sort($uncached);

        $cachedP95 = $this->percentile($cached, 0.95);
        $uncachedP95 = $this->percentile($uncached, 0.95);

        return [
            'iterations' => $iterations,
            'cached_p50_ms' => $this->percentile($cached, 0.50),
            'cached_p95_ms' => $cachedP95,
            'uncached_p50_ms' => $this->percentile($uncached, 0.50),
            'uncached_p95_ms' => $uncachedP95,
            'speedup' => $cachedP95 > 0.0 ? round($uncachedP95 / $cachedP95, 2) : 0.0,
        ];
    }

    /**
     * @param callable(): mixed $work
     */
    private function time(callable $work): float
    {
        $start = hrtime(true);
        $work();

        return (hrtime(true) - $start) / 1_000_000;
    }

    /**
     * @param list<float> $sorted
     */
    private function percentile(array $sorted, float $p): float
    {
        if ($sorted === []) {
            return 0.0;
        }

        $index = (int) ceil($p * count($sorted)) - 1;

        return round($sorted[max(0, min($index, count($sorted) - 1))], 4);
    }
}
