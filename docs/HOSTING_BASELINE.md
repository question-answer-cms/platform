# Hosting baseline

The minimum environment QuestionAnswer installs, runs and updates on. It is adopted by `GOV-005`; [HOST-001](#host-001-verification-slots-pending-12) records the measurements that confirm it on real hosts. Where this document and an implementation disagree, this document is the contract and the implementation is the bug.

The promise it serves is in [PROJECT_CHARTER](PROJECT_CHARTER.md): ordinary shared hosting, no mandatory Node, Redis, APCu, Docker, SSH or persistent daemon. Everything below is expressed as a requirement the installer can check, not as advice.

## Platform

| Requirement | Value | Why |
| --- | --- | --- |
| PHP | **8.5.0 minimum**, latest 8.5.x patch required | The code targets 8.5 language features (`readonly` classes, typed properties) and the project policy is that patch releases are applied, not optional |
| Database | **MySQL 8.4 LTS** or **MariaDB 10.11 LTS** | Both are supported equally; see [DATA_MODEL](DATA_MODEL.md) for the shared SQL subset |
| Web server | Any server that can run PHP 8.5 and set `DOCUMENT_ROOT` to `public/` | Apache, Nginx, LiteSpeed and shared-hosting panels all qualify |
| HTTPS | **Required** | Passkeys, `Secure` cookies and HSTS depend on it; the installer refuses to complete over plain HTTP except on `localhost` |
| `open_basedir` | May restrict the install root; must include `storage/` | Private storage lives outside the document root |

The installer warns when the running PHP patch is behind the newest 8.5.x it knows about, and refuses to proceed below 8.5.0.

## Required extensions

These are hard requirements. The installer fails closed when one is missing, and `composer.json` declares the same set so a developer sees it at dependency-resolution time rather than at first request.

| Extension | Needed for | Behaviour when missing |
| --- | --- | --- |
| `pdo_mysql` | Every database access | Fatal at preflight; no workaround |
| `sodium` | `SecretBox` AEAD for TOTP seeds, SMTP passwords, DKIM keys, AI keys | **Fails closed.** There is no plaintext fallback; a host without `sodium` cannot be installed |
| `openssl` | TLS for SMTP, optional DKIM signing, secure token generation helpers | Fatal at preflight |
| `mbstring` | UTF-8 normalisation, length limits, locale-aware casing and bidi stripping | Fatal at preflight |

`json`, `ctype`, `filter`, `hash`, `pcre` and `session` are compiled into the supported PHP builds; the installer still checks them because a hardened host can disable any of them.

## Optional extensions

Each unlocks a capability. Absence must degrade a feature, never block the install.

| Extension | Unlocks | Behaviour when missing |
| --- | --- | --- |
| `intl` | ICU plural and select rules, locale-aware collation and number formatting | Reduced fallback: plural handling for the default locale only, documented in ADR 0001's open decisions; reported in admin health |
| `zip` | Release ZIP import and extension archive handling in the browser | Updater falls back to the documented manual upload path |
| `curl` | Faster outbound HTTP for AI providers, IndexNow and webhooks | Falls back to stream wrappers; SSRF checks are unchanged either way |
| `apcu` | Shared in-process cache uplift (L2/L3) | File cache only; this is the baseline, not a degradation |
| `gd` | Social card image generation | Default static card is served; admin health reports the reduced capability (`SEO-004`) |

## Limits

| Limit | Minimum | Recommended | Notes |
| --- | --- | --- | --- |
| `memory_limit` | **128M** | 256M | Below 128M the installer refuses. The framework's own peak target is 8 MB per request ([PERFORMANCE](PERFORMANCE.md)); the headroom is for image generation and large exports |
| `max_execution_time` | **30s** | 60s | Long work is bounded and resumable; nothing legitimate needs an unbounded request |
| `upload_max_filesize` | 8M | 16M | Admin-controlled; the upload guard enforces the same cap (`SEC-006`) |
| `post_max_size` | ≥ `upload_max_filesize` | 12M+ | A post smaller than the upload limit silently drops files |
| `max_input_vars` | 1000 | 2000 | Large admin forms post many fields |

The installer reports each value and refuses only the two that are hard floors: `memory_limit` below 128M and `max_execution_time` below 30s.

## Job execution model

Background work is **optional cron, never required**: sitemap, feed, `llms.txt` and social-card regeneration, queued mail, IndexNow notifications, retention cleanup and updates all run from a database-backed `jobs` table (`CORE-013`).

- **With cron** the operator schedules `bin/qa jobs:run`, which drains a bounded batch.
- **Without cron** a **bounded, single-flight opportunistic runner** executes a small batch after the response has been flushed, subject to the request's remaining time budget. It never starts unbounded work inside a request and never delays the response.
- **Finish-request support** is what makes the opportunistic runner cheap: `fastcgi_finish_request()` on PHP-FPM or `litespeed_finish_request()` on LiteSpeed lets the client receive the response before the batch runs. When neither exists, the batch is deferred to the next request instead — the behaviour is a timing difference, not a correctness one.

No persistent worker, supervisor or daemon is required or supported in the baseline.

## Filesystem

- `public/` is the only web-reachable directory; `storage/`, `config/` and `database/` sit outside it.
- `storage/` must be writable by the PHP user; the recommended modes are `0750` for directories and `0640` for files (`SEC-I-01`).
- The application's own files are writable by the PHP user on shared hosting, because the updater replaces them without SSH. That is a documented non-goal, not an oversight ([THREAT_MODEL](THREAT_MODEL.md), abuse case 18).
- No writable temporary directory outside `storage/` is assumed.

## Installer preflight list

The browser installer runs exactly these checks and reports each as pass, warn or fail. `docs/INSTALL_UPDATE.md` describes the flow; this is the authoritative list of what it verifies.

| Check | Pass condition | On failure |
| --- | --- | --- |
| PHP version | ≥ 8.5.0 | Fail |
| PHP patch freshness | newest known 8.5.x | Warn |
| Required extensions | all four present | Fail |
| Optional extensions | recorded for the health report | Informational |
| `memory_limit` | ≥ 128M | Fail |
| `max_execution_time` | ≥ 30s | Fail |
| Upload limits | recorded, and `post_max_size` ≥ `upload_max_filesize` | Warn |
| `DOCUMENT_ROOT` | resolves to `public/` | Fail |
| Private paths | `storage/`, `config/`, `database/` not web-reachable | Fail |
| Storage writable | PHP user can write `storage/` | Fail |
| HTTPS | active, or `localhost` | Fail |
| Database connection | MySQL 8.4 / MariaDB 10.11, `utf8mb4`, InnoDB | Fail |
| Finish-request support | `fastcgi_finish_request` or `litespeed_finish_request` | Informational |
| Cron availability | recorded for the job model | Informational |

## `composer.json` platform requirements

`composer.json` mirrors this baseline so the requirement surfaces before deployment: `require` carries `php: ~8.5.0` and the four required `ext-*` entries, and `config.platform.php` pins `8.5.0` so dependency resolution matches the minimum rather than the developer's machine.

Optional extensions are deliberately **not** declared as Composer requirements: they must degrade, not block, and a Composer requirement would turn an optional capability into an install failure.

## HOST-001 verification status

`HOST-001` (#12) has now run against two reproducible container stacks; the measured values, the blockers and the remaining gaps are in [HOST-001 results](HOST-001-SHARED-HOSTING.md). This table stays as the index of what is proven and what a real panel host must still confirm.

| Slot | Measurement | Method | Provenance |
| --- | --- | --- | --- |
| V1 | Actual PHP version and enabled modules | `php -v`, `php -m` | Two hosts |
| V2 | `open_basedir` and disabled functions | `ini_get`, `phpinfo` excerpt | Two hosts |
| V3 | OPcache settings (`enable`, `memory_consumption`, `max_accelerated_files`, `validate_timestamps`, `jit`) | `ini_get` | Two hosts |
| V4 | `memory_limit`, `max_execution_time`, upload limits | `ini_get` | Two hosts |
| V5 | `fastcgi_finish_request` / `litespeed_finish_request` availability | `function_exists`, timing check | Two hosts |
| V6 | Cron availability and permitted schedule granularity | panel inspection | Two hosts |
| V7 | File ownership and whether `storage/` can live outside the web root | upload test, `stat` | Two hosts |
| V8 | Whether the application's own files are writable by the PHP user | write test | Two hosts |
| V9 | Ceiling for `memory_limit` and `max_execution_time` an operator can raise to | panel inspection | One host |
| V10 | Whether an outbound connection on 465/587 is permitted, for SMTP | connection attempt | Two hosts |

**Measured:** V1, V3, V4, V5 (negative case only), V6, V7, V8, and V10 from the measurement network rather than a host. **Open:** V2 and V9 are panel settings a container cannot impose; V5's positive case needs PHP-FPM or LiteSpeed, which neither stack provides. The remaining work is one cPanel and one Plesk installation — see [Still unmeasured](HOST-001-SHARED-HOSTING.md#still-unmeasured).

Three of these results changed the emphasis of the baseline above rather than its content: `pdo_mysql` is genuinely absent from an unconfigured host, so the preflight failure is the common case; the finish-request fallback is the default under mod_php rather than a rare path; and stock `opcache.max_accelerated_files` (10000) is half the recommended value, which is why the larger settings are documented as uplifts.

## Change control

This baseline changes by pull request. Raising a floor (a newer PHP patch, an added required extension) is a compatibility change and needs its own justification; lowering one needs an ADR, because the charter's hosting promise is what makes it credible.
