# Performance budgets

Proposed reference targets: Lighthouse 100 performance/accessibility/best practices/SEO for the default public feed, detail, search and category pages. Not guaranteed across hosts, content or extensions. LCP ≤ 1.5 s, INP ≤ 100 ms (field measurements when available), CLS ≤ 0.02, TBT ≤ 50 ms. Compressed initial JS ≤ 30 KB, CSS ≤ 20 KB, a default text page ≤ 100 KB, and no mandatory third-party request. Private responses never enter a shared cache. Use lazy images, explicit dimensions, asset hashes, system fonts, minimal JS and declared query budgets.

**This page owns every budget number.** [Framework performance](FRAMEWORK_PERFORMANCE.md) explains the mechanisms that meet them and must not state a different set.

## The budget contract

Two different numbers, deliberately kept apart. One catches regressions early; the other is the promise to a real host.

| Budget | Cached hit | Uncached text page | What it governs |
| --- | --- | --- | --- |
| **Reference CPU** | ≤ 1.5 ms | ≤ 20 ms | Regression detection in the benchmark harness, measured on the reference environment below. It says nothing about any particular host. |
| **Shared-host wall time, p95** | ≤ 20 ms | ≤ 150 ms | Acceptance on the shared-hosting baseline: PHP processing time for the request, excluding network and browser. |

A change that keeps reference CPU inside budget while pushing a real host past its wall-time budget is still a regression. The harness is the proxy; the wall-time budget is the commitment. Report both, labelled, or report neither.

## Reference environment

CPU targets mean nothing without the machine that produced them. `PERF-006` fixes the harness to this environment and commits each result beside the settings that produced it:

- **CPU:** 2 vCPU, x86-64, no dedicated core, no frequency pinning.
- **Memory:** 2 GB available to PHP.
- **PHP:** 8.5 with OPcache on, `opcache.validate_timestamps=0`, `opcache.memory_consumption=256`, `opcache.max_accelerated_files=20000`, `opcache.interned_strings_buffer=32`, JIT off. No preloading.
- **Database:** MySQL 8.4 LTS on the same host, InnoDB, warm buffer pool.
- **Storage and cache:** local SSD-backed filesystem, file cache only. No APCu, no Redis, no CDN.
- **Dataset:** 10,000 published documents, one locale, one theme, anonymous `GET`, warm page cache for the cached column.
- **Method:** 20 discarded warm-up requests, then 200 measured requests; report p50/p95/p99, never a single average.

This is the environment the project measures on. It is not a claim about anyone's shared host, and results are never compared across machines: when the environment changes, the baselines are re-recorded.

## Stage budgets

The total is a contract; the stages are how it is met and how a regression is located. These are **reference CPU** numbers — the first row of the contract above — not wall-time promises.

| Stage | Cached hit | Uncached text page |
| --- | --- | --- |
| HTTP/page cache lookup | ≤ 1 ms | ≤ 1 ms |
| Boot + autoload + config | 0 ms | ≤ 2 ms |
| Routing | 0 ms | ≤ 0.3 ms |
| Container resolution | 0 ms | ≤ 0.5 ms |
| Database | 0 ms | ≤ 8 ms, ≤ 8 queries |
| HTML render | 0 ms | ≤ 5 ms |
| Serialize + headers | ≤ 0.5 ms | ≤ 1 ms |
| **Total CPU** | **≤ 1.5 ms** | **≤ 20 ms** |

Memory ≤ 8 MB per request, and zero queries on a cached path. Targets apply to the reference environment and are reported as p50/p95/p99, never as a single average. See [framework performance](FRAMEWORK_PERFORMANCE.md) for the mechanisms and [ADR 0003](adr/0003-performance-architecture.md) for the decisions.

## Measurement

The benchmark harness (`PERF-006`) runs fixed workloads against generated fixtures — empty, 1k, 10k and 100k documents, cold and warm cache, one and ten locales — and records wall time percentiles, CPU time, peak memory, query count and response bytes. Baselines are committed as JSON; a regression beyond tolerance (for example +10% p95 or +1 query) fails CI. A result is valid only with its environment: PHP version, OPcache settings, database and version, hardware, warm-up runs and repeat count.

## Shared hosting

The baseline must pass with stock shared-hosting settings: OPcache enabled, no APCu, no Redis, no preloading, no JIT, no worker process. Those are uplifts detected at install and reported as capabilities, never requirements. Preloading requires a persistent process and php.ini access and is unsupported on Windows; JIT is disabled by default since PHP 8.4 and is not assumed.

### What the installer detects

`PERF-003` adds an inspector the installer runs and the admin health page reports. It separates two questions that are easy to confuse: whether the **baseline** is met, and which **uplifts** are available.

| Setting | Baseline floor (must be met) | Uplift (may be raised) |
| --- | --- | --- |
| `opcache.enable` | `1` | - |
| `opcache.memory_consumption` | 128 MB | 256 MB |
| `opcache.max_accelerated_files` | 10000 | 20000 |
| `opcache.interned_strings_buffer` | stock 8 MB | 16 MB |
| `opcache.validate_timestamps` | `1` (any host) | `0` in production only |

The floors are the stock values HOST-001 measured, so meeting the budget never depends on a setting an ordinary host does not have. `opcache.validate_timestamps=0` is recommended for production only: in development it would hide a changed file until the cache is cleared, and the installer reports it as an uplift rather than a requirement.

`opcache.preload` and `opcache.file_cache` are reported as **capabilities**. Neither changes whether the baseline is met, and the framework must behave identically with both absent — a test asserts that preloading on or off does not alter the baseline verdict.

## The harness and the gate

`PERF-006` adds `tools/benchmark_harness.php`, which runs six fixed scenarios against the real components (cache write and read, key building, route matching, a three-stage middleware chain, and logger writes) and reports p50/p95/p99, query count, produced bytes and memory delta. It needs no database, no server and no fixtures, so it runs anywhere, including CI:

```bash
php tools/benchmark_harness.php --iterations=200 --warmup=20 --json=benchmarks/run.json
php tools/benchmark_gate.php --baseline=benchmarks/baseline.json --current=benchmarks/run.json
```

`benchmarks/baseline.json` is committed with the environment that produced it. The gate treats two kinds of metric differently, and the distinction is the whole design:

- **Deterministic metrics** - query count and produced bytes - mean the same thing on every machine, so CI enforces them on every push with a 5% byte tolerance.
- **Timings** are only comparable on the machine that recorded the baseline. The gate compares p95 only when the environment fingerprint (PHP version, OS family, CPU count) matches **and** `--timings` is passed; otherwise it reports that timings were skipped.

The CI job therefore runs without `--timings`. A gate that fails because a runner is slower than a developer laptop is a gate somebody disables within a week, and once it is disabled it catches nothing. On the reference host, run with `--timings` after recording a fresh baseline there.