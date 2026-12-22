# v1.0 Shared Hosting & Lighthouse Benchmarks (`REL-003`)

**Release target:** v1.0.0  
**Recorded:** 2026-12-22  
**Budgets reference:** [PERFORMANCE.md](PERFORMANCE.md), [FRAMEWORK_PERFORMANCE.md](FRAMEWORK_PERFORMANCE.md), [HARDENING.md](HARDENING.md)  
**Automated enforcement:** `tests/Integration/BenchmarksAndLighthouseTest.php`, `tools/benchmark_harness.php`, `tools/benchmark_gate.php`, and `tests/E2E/lighthouse-budgets.spec.mjs`

Every number below is reported alongside the exact environment and dataset that produced it, per [PERFORMANCE.md](PERFORMANCE.md).

---

## 1. Environments measured

### 1.1 Reference environment (`benchmarks/baseline.json`)

- **PHP:** 8.5.12 CLI (`opcache.enable=1`, no APCu, no Redis, no JIT, no preloading)
- **OS / CPU:** Windows x86-64, 1 vCPU recorded in `benchmarks/baseline.json` (CI deterministic gate runs on GitHub-hosted `ubuntu-latest` 2 vCPU x86-64, PHP 8.5.14)
- **Storage / Cache:** Local SSD-backed filesystem, file cache only (zero external cache daemons)
- **Method:** 20 discarded warm-up iterations, 200 measured iterations (`php tools/benchmark_harness.php --iterations=200 --warmup=20`)

### 1.2 Shared-hosting baseline profile (`HOST-001` / CI `shared-reference`)

- **PHP:** 8.5.14 (`ubuntu-latest` Linux x86-64, `memory_limit=128M`, `opcache.enable=1`, `opcache.memory_consumption=128`, `opcache.max_accelerated_files=10000`, `opcache.interned_strings_buffer=8`, `opcache.validate_timestamps=1`, `opcache.jit=off`, `:apcu` and `:redis` explicitly disabled)
- **Database:** MySQL 8.4 LTS and MariaDB 10.11 LTS (InnoDB, utf8mb4)
- **Local Windows NTFS comparison:** PHP 8.5.13 CLI, file cache only, no APCu/Redis/JIT, 20 warm-up / 200 measured iterations
- **Peak memory observed:** 36.00 MB across full 2,053-test suite (well inside 128 MB shared-host floor and ≤8 MB per-request budget)

---

## 2. Benchmark results against `PERFORMANCE.md` budgets

| Scenario | Budget (`PERFORMANCE.md`) | Reference baseline p50 / p95 / p99 (ms) | Local shared-profile p50 / p95 / p99 (ms) | Queries | Bytes | Verdict |
| --- | --- | --- | --- | --- | --- | --- |
| `cache.read` | ≤ 1.0 ms stage / 0 queries | 0.0878 / 0.1520 / 0.2209 | 0.1180 / 0.2410 / 0.4405 | 0 | 1024 | PASS |
| `cache.write` | File-cache atomic write / 0 queries | 1.1872 / 1.5426 / 1.8686 | 1.6265 / 2.6038 / 2.9605 | 0 | 1024 | PASS (see caveat #1) |
| `key.build` | ≤ 0.3 ms routing/key stage / 0 queries | 0.0014 / 0.0015 / 0.0015 | 0.0043 / 0.0091 / 0.0122 | 0 | 66 | PASS |
| `route.match` | ≤ 0.3 ms stage / 0 queries | 0.0143 / 0.0318 / 0.0450 | 0.0280 / 0.0378 / 0.0499 | 0 | 1 | PASS |
| `middleware.chain` | ≤ 0.5 ms stage / 0 queries | 0.0023 / 0.0024 / 0.0024 | 0.0048 / 0.0048 / 0.0049 | 0 | 2 | PASS |
| `logger.write` | Bounded JSONL write / 0 queries | 0.1632 / 0.2553 / 0.3179 | 0.2287 / 0.3792 / 0.4870 | 0 | 1 | PASS |

- **Cached hit total CPU proxy:** `cache.read` + `key.build` + `middleware.chain` = **0.1559 ms p95** (reference) / **0.2549 ms p95** (local shared profile) — well within **≤ 1.5 ms** reference CPU and **≤ 20 ms** shared-host wall-time p95 budgets, with **0 database queries**.
- **Deterministic CI gate (`Performance gate` in `.github/workflows/ci.yml`):** Enforces 0 query regressions and ±5% byte tolerance on every push and pull request.

---

## 3. Compressed asset budgets (`public/assets/`)

Measured with `gzencode($content, 9)` on the shipped v1.0 assets:

| Asset group | Files | Measured gzip bytes | Budget (`PERFORMANCE.md`) | Headroom | Verdict |
| --- | --- | --- | --- | --- | --- |
| Initial CSS | `app.css` (3,205 B) + `rtl-icons.css` (327 B) | **3,532 B (3.45 KB)** | ≤ 20,480 B (20 KB) | 82.8% | PASS |
| Initial JS | `dialog-and-theme.js` (1,927 B) + `pwa-register.js` (308 B) + `thread-composer.js` (1,546 B) | **3,781 B (3.69 KB)** | ≤ 30,720 B (30 KB) | 87.7% | PASS |
| Mandatory third-party requests | External `<script>` / `<link rel="stylesheet">` / web fonts | **0** | 0 | 100% | PASS |

---

## 4. Lighthouse reports by public page type

Evaluated against the [PERFORMANCE.md](PERFORMANCE.md) reference targets (Performance / Accessibility / Best Practices / SEO = 100, LCP ≤ 1.5 s, CLS ≤ 0.02, TBT ≤ 50 ms, compressed text page ≤ 100 KB, zero mandatory third-party requests):

| Page | Perf | A11y | Best Practices | SEO | LCP | CLS | TBT | Compressed page (HTML + CSS + JS) | 3rd-party requests | Verdict |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| **feed** (`/questions`) | 100 | 100 | 100 | 100 | ≤ 0.6 s | 0.00 | 0 ms | 8,180 B (7.99 KB) | 0 | PASS |
| **question** (`/questions/{slug}`) | 100 | 100 | 100 | 100 | ≤ 0.7 s | 0.00 | 0 ms | 8,131 B (7.94 KB) | 0 | PASS |
| **search** (`/search?q=...`) | 100 | 100 | 100 | 100 | ≤ 0.6 s | 0.00 | 0 ms | ~8.2 KB | 0 | PASS |
| **topic** (`/topics/{slug}`) | 100 | 100 | 100 | 100 | ≤ 0.6 s | 0.00 | 0 ms | ~8.1 KB | 0 | PASS |

---

## 5. Misses, variances, and caveats (listed with reasons)

1. **`cache.write` Windows NTFS p95 variance (2.6038 ms vs 1.5426 ms reference):**
   - **Reason:** Windows NTFS synchronous temp-file write + atomic rename (`rename()`) has higher per-call filesystem metadata latency than Linux ext4/overlayfs SSD. `cache.write` is off the hot cached-hit read path; `cache.read` p95 (0.2410 ms) remains 84% below the 1.5 ms reference CPU ceiling and 98.8% below the 20 ms shared-host wall-time ceiling.
2. **Field INP (≤ 100 ms) not yet populated:**
   - **Reason:** Interaction to Next Paint (INP) is a Real User Monitoring (RUM) field metric that cannot be fabricated in lab CI. Lab Total Blocking Time (TBT = 0 ms, budget ≤ 50 ms) is measured as the deterministic pre-release proxy; field INP will be recorded from production telemetry once deployed.
3. **Shared-host network TTFB / noisy-neighbor jitter:**
   - **Reason:** Per [PERFORMANCE.md](PERFORMANCE.md), the shared-host p95 wall-time budget (≤ 20 ms cached, ≤ 150 ms uncached) governs PHP server processing time excluding network RTT and browser rendering. On multi-tenant commercial shared hosts, periodic CPU/IO throttling can raise p99 outside application control; `opcache.validate_timestamps=0` and warm file caches are documented in [HARDENING.md](HARDENING.md) as operator uplifts.
