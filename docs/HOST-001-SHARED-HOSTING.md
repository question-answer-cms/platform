# HOST-001 — shared-hosting platform results

What was measured, on which stacks, and what it means for the hosting baseline in [HOSTING_BASELINE](HOSTING_BASELINE.md). Adopted under `HOST-001` (#12).

**What this is.** Two reproducible container stacks plus one HTTP probe, run from the committed scripts under [`tests/hosting/`](../tests/hosting/). **What this is not.** A container is representative of a shared host, not identical to one: a cPanel/LiteSpeed or Plesk/Apache panel imposes its own `php.ini`, `open_basedir`, `disable_functions`, cron and file ownership on top of the image. Every row below states its provenance, and the section [Still unmeasured](#still-unmeasured) names what a panel host must confirm.

## Method

| Stack | Image | Why it is here |
| --- | --- | --- |
| A | `php:8.5-cli-alpine` — Alpine Linux v3.24, PHP 8.5.13 | The smallest plausible shared-hosting userland (musl, busybox) |
| B | `php:8.5-apache` — Debian GNU/Linux 13 (trixie), PHP 8.5.13 | The common Debian/Apache/mod_php shape, where PHP runs as `www-data` |
| C | Stack B, over HTTP | The only honest way to measure ownership: a CLI probe runs as root and can write anywhere |

Reproduce:

```sh
docker run --rm -v "$PWD:/work" -w /work php:8.5-cli-alpine sh tests/hosting/probe-cli.sh
docker run --rm -v "$PWD:/work" -w /work php:8.5-apache      sh tests/hosting/probe-cli.sh
docker run --rm -v "$PWD:/work" -w /work php:8.5-apache      sh tests/hosting/probe-http.sh
```

Run on 2026-12-06 from this workstation's Docker Desktop (29.10.1). Results are environment-specific where marked.

## V1 — PHP version and modules

| | A (Alpine) | B (Debian) | C (Debian HTTP) |
| --- | --- | --- | --- |
| PHP | 8.5.13 | 8.5.13 | 8.5.13 |
| SAPI | `cli` | `cli` | `apache2handler` |
| Modules | identical set: `ctype curl date dom fileinfo filter hash iconv json lexbor libxml mbstring mysqlnd openssl pcre PDO pdo_sqlite Phar posix random readline Reflection session SimpleXML sodium SPL sqlite3 standard tokenizer uri xml xmlreader xmlwriter Zend OPcache zlib` | same | same |

The baseline's PHP floor (8.5.0, latest patch) is satisfied by both images at 8.5.13.

## V2 — `open_basedir` and disabled functions

| | A | B |
| --- | --- | --- |
| `open_basedir` | empty (unset) | empty (unset) |
| `disable_functions` | empty (unset) | empty (unset) |

Neither image restricts anything, which is the worst case for the project: **the installer cannot assume `open_basedir` exists**, and it must work when it does. A panel host routinely sets both, so the baseline's requirement that `open_basedir` include `storage/` must be verified at install rather than assumed — the preflight already fails when private paths are web-reachable.

## V3 — OPcache

| Setting | A | B | Baseline expectation |
| --- | --- | --- | --- |
| `opcache.enable` | 1 | 1 | On |
| `opcache.enable_cli` | 0 | 0 | Off is expected; CLI runs are not the request path |
| `opcache.memory_consumption` | 128 | 128 | 128–256 MB |
| `opcache.max_accelerated_files` | 10000 | 10000 | ≥ 20000 recommended |
| `opcache.interned_strings_buffer` | 8 | 8 | 16–32 MB |
| `opcache.validate_timestamps` | 1 | 1 | `0` in production, `1` in development |
| `opcache.jit` | disable | disable | Leave disabled |

The stock images sit at the **low end** of every recommended value. That supports `PERF-003`'s position that stock shared hosting is the baseline and the larger values are uplifts — but `max_accelerated_files` at 10000 is below the corpus of compiled templates the architecture plans, so the baseline's "raise before blaming the framework" advice is now evidence-backed.

## V4 — Memory, execution time and upload limits

| Setting | A (CLI) | B (CLI) | C (HTTP) | Baseline |
| --- | --- | --- | --- | --- |
| `memory_limit` | 128M | 128M | 128M | **128M floor — met exactly** |
| `max_execution_time` | 0 | 0 | **30** | 30s floor |
| `upload_max_filesize` | 2M | 2M | 2M | 8M recommended |
| `post_max_size` | 8M | 8M | 8M | ≥ upload |

Two findings worth carrying into the installer:

1. **CLI reports `max_execution_time = 0`** (unlimited) while the web SAPI reports 30. A preflight that reads only one SAPI can pass or fail wrongly, so the check must run through the web SAPI — which is how the installer runs.
2. **`upload_max_filesize = 2M` is the stock default**, well under the 8M the baseline recommends. Uploads above 2 MB fail at the web server before the application's guard sees them, so the installer's warning is not cosmetic.

## V5 — Finish-request support

| Function | A (CLI) | B (CLI) | C (Apache) |
| --- | --- | --- | --- |
| `fastcgi_finish_request` | no | no | **no** |
| `litespeed_finish_request` | no | no | no |

**`fastcgi_finish_request` is FPM-only**, so mod_php hosts — a large share of shared hosting — cannot use it, and the CLI reports `no` for both because neither function exists outside those SAPIs. The consequence is concrete: on a mod_php host the bounded opportunistic runner **defers its batch to the next request**, exactly the fallback the baseline documents. The baseline wording "when neither exists, the batch defers" is therefore not hypothetical; it is the default on this stack.

This is the one capability whose *positive* case is untested here: confirming `fastcgi_finish_request` under PHP-FPM needs an FPM worker and a FastCGI client, which these images do not provide. It is listed under [Still unmeasured](#still-unmeasured).

## V6 — Cron

| | A (Alpine) | B (Debian) |
| --- | --- | --- |
| Cron daemon | `crond` present | **none** |
| `crontab` | present | **absent** |

Two stock images, opposite answers. That is the strongest argument for the cron-optional model: a host may have no cron at all, and the application must still regenerate artifacts and deliver mail. On stack B the opportunistic runner is the **only** path, which makes its bounded, single-flight behaviour a correctness requirement rather than an optimisation.

## V7 — File ownership and `storage/` outside the web root

Measured over HTTP as `www-data` (uid 33), because a CLI probe running as root proves nothing:

| Check | Result |
| --- | --- |
| Web user | `www-data`, uid 33 |
| Document root | `/var/www/html` |
| Directory outside the document root writable by the web user | **yes** — created `/srv/qa-storage`, wrote 2 bytes, read back `ok` |
| Is that directory under the document root? | **no** |
| Application files writable by the web user | **yes** |

The baseline's filesystem requirement is satisfied: private storage can live outside the web root and the PHP user can write it. The last row confirms the documented non-goal from [THREAT_MODEL](THREAT_MODEL.md) (abuse case 18) — on this shape of hosting the web user owns the application code, so any arbitrary file write is code execution. That is why the updater and compiler are the only code that writes PHP.

## V8 — Required and optional extensions

| Extension | A | B | Baseline verdict |
| --- | --- | --- | --- |
| `pdo_mysql` | **no** | **no** | **Required — absent in both stock images** |
| `sodium` | yes | yes | Required — present |
| `openssl` | yes | yes | Required — present |
| `mbstring` | yes | yes | Required — present |
| `json`, `ctype`, `filter` | yes | yes | Required — present |
| `intl` | no | no | Optional — absent |
| `zip` | no | no | Optional — absent |
| `curl` | yes | yes | Optional — present |
| `apcu` | no | no | Optional — absent (the baseline default) |
| `gd` | no | no | Optional — absent |

**The headline blocker: the stock PHP image ships `pdo_sqlite` but not `pdo_mysql`**, so neither stack meets the baseline out of the box. `docker-php-ext-install pdo_mysql` builds it from the bundled source and resolves it — verified on stack B: `build_status=0`, `pdo_mysql=yes`. A real shared host enables `pdo_mysql` in the panel, and the extension set an operator sees is the host's, not the image's; the value of this measurement is that the installer must treat a missing `pdo_mysql` as a **hard preflight failure**, which is what the baseline already says.

## V9 — Operator-raisable ceilings

Not measurable from inside a container: the ceiling is a panel setting. The images report the defaults above (128M, 30s, 2M upload) and impose no ceiling of their own. This slot stays open for a panel host.

## V10 — Outbound SMTP ports

| Port | Result |
| --- | --- |
| 587 | reachable |
| 465 | reachable |

Measured from this workstation's network, **not** from a shared host. Shared hosts commonly block 25 and sometimes 465/587, which is why the baseline defaults to a transactional SMTP relay over 465/587 and why `MAIL-002` treats a blocked port as a diagnostic rather than a crash. This row is environment-specific and must be re-measured per deployment.

## Blockers, and what to do about each

| Blocker | Impact | Workaround or scope change |
| --- | --- | --- |
| `pdo_mysql` absent from stock images | Install fails the preflight | Enable in the panel; in a container, `docker-php-ext-install pdo_mysql` (verified). No scope change — the baseline's hard requirement stands |
| `intl`, `zip`, `gd` absent | Reduced fallbacks | Already scoped: ADR 0001's reduced plural fallback, the manual upload path, the default social card |
| `max_execution_time = 0` under CLI | A SAPI-blind preflight would pass a host that limits web requests | **Scope note:** the installer must evaluate limits through the web SAPI, which it does by running as a request |
| `upload_max_filesize = 2M` | Uploads above 2 MB fail before application checks | Warn at install, as the baseline specifies; the upload guard's message should name the host limit |
| No `fastcgi_finish_request` under mod_php | Opportunistic runner defers to the next request | **Scope note:** the baseline's deferral path is the common case, not the edge case; `PERF` tasks must not assume finish-request exists |
| No cron in stack B | Queued mail and artifact regeneration depend entirely on the opportunistic runner | No scope change: the cron-optional model already requires this |
| Application files writable by `www-data` | Any file write is code execution | No scope change: documented non-goal; the mitigations are the update-integrity and compiler controls already in place |

## Still unmeasured

These are honestly open, and the baseline's V-slots remain the tracker:

- **LiteSpeed.** `litespeed_finish_request` and LSAPI behaviour need a LiteSpeed/OpenLiteSpeed host. Neither stack here is LiteSpeed, so the capability is recorded as absent, not as unsupported.
- **PHP-FPM finish-request.** Confirming `fastcgi_finish_request` exists requires an FPM worker and a FastCGI client.
- **A real panel host.** `open_basedir`, `disable_functions`, cron granularity, `memory_limit` ceilings and outbound port policy are all panel settings that a container cannot reproduce. One cPanel and one Plesk installation would close V2, V6, V9 and V10 definitively.
- **Sustained load.** These are configuration measurements, not performance ones; the benchmark harness is `PERF-006`.

## What this changes in the baseline

Nothing in [HOSTING_BASELINE](HOSTING_BASELINE.md) is contradicted. Three statements gain evidence and one gains emphasis: the memory floor is met exactly by stock images; the OPcache recommendations are above stock and therefore correctly framed as uplifts; `pdo_mysql` is a genuine preflight failure on an unconfigured host; and the finish-request fallback is the default on mod_php rather than a rare path.
