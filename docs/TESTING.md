# Quality gates

This page is the gate register: every quality gate, the tool that enforces it, the milestone at which it becomes a required check, and who owns it. PHP 8.5 lint, PHPUnit, PHPStan, a coding standard, Composer audit, secret scanning, architecture boundaries, browser tests, axe, Lighthouse CI, load tests, OpenAPI and MCP contract tests, and OWASP ZAP all appear below with a milestone, so a gate is never "someday".

Two rules make the register usable:

- **A gate is required only when its job runs on every pull request.** [ADR 0007](adr/0007-colnera-and-spec-kit-tooling.md) D4 forbids requiring a check that can be skipped: a conditional job that never reports blocks honest work, and a green check that did nothing is worse than no check.
- **A number is only reported with the environment and dataset that produced it**, and a control without a negative test is unimplemented regardless of the code present.

## Gate register

`M0` is the current milestone (`001-m0-governance-and-contracts`); later milestones are the folders under [`specs/`](../specs/).

| Gate | Tool | Required from | Owner |
| --- | --- | --- | --- |
| Backlog dependency graph | `tools/validate_backlog.py` | M0 — now | Maintainer |
| Spec Kit parity with the ledger | `tools/validate_specs.py` | M0 — now | Maintainer |
| Layer boundaries, PSR-4, `strict_types` | `tools/validate_architecture.py` | M0 — now | Maintainer (architecture) |
| PHP syntax | `php -l` | M0 — now | Maintainer |
| Composer manifest | `composer validate --strict` | M0 — now | Maintainer |
| Secret scanning | gitleaks | M0 — now | Maintainer (security) |
| Workflow lint | actionlint | M0 — now | Maintainer (CI) |
| Repository policy (pinned actions, no committed env files) | `policy` job in `security.yml` | M0 — now | Maintainer (CI) |
| Python static analysis | bandit, medium and above | M0 — now | Maintainer |
| Composer dependency audit | `composer audit --locked` | v0.1, once `composer.lock` exists | Maintainer |
| Dependency review | `actions/dependency-review-action` | v0.1, once `composer.lock` exists | Maintainer |
| PHP unit and integration tests | PHPUnit | v0.1 — `TEST-001` (#17) | Maintainer |
| PHP static analysis | PHPStan | v0.1 — `TEST-001` (#17) | Maintainer |
| Coding standard | PHP_CodeSniffer (`phpcs`) with the PSR-12 standard | v0.1 — `TEST-001` (#17) | Maintainer |
| Contract test suites | PHPUnit under `tests/Contract/` | v0.1 | Contracts workstream lead |
| Compiler determinism and cycle detection | PHPUnit | v0.1 — `PERF-002` | Core workstream lead |
| Benchmark harness and query budgets | benchmark harness | v0.1 — `PERF-006` | Performance workstream lead |
| Security negative tests (`SEC-J-01`) | PHPUnit | v0.2 | Security workstream lead |
| Localization and pseudo-locale rendering | PHPUnit plus render checks | v0.2 | Localization workstream lead |
| SEO artifacts (sitemaps, feeds, JSON-LD, Markdown, `llms.txt`) | XSD/RFC validators and snapshots | v0.3 | SEO workstream lead |
| Accessibility | axe plus keyboard and RTL snapshots | v0.3 | UI workstream lead |
| Asset budgets and Lighthouse | Lighthouse CI | v0.3 — `UI-008` | UI workstream lead |
| Browser end-to-end | Playwright | v0.3 | UI workstream lead |
| REST/OpenAPI contracts | contract tests | v0.4 | API workstream lead |
| MCP tool and resource contracts | contract tests | v0.6 | API workstream lead |
| Installer, updater and recovery | PHPUnit plus fixture hosts | v0.5 | Installer workstream lead |
| Cross-database & shared-host integration (`REL-001`) | PHPUnit full suite on MySQL 8.4 and MariaDB 10.11 (`integration` matrix in `ci.yml`) | v1.0 | Maintainer (release) |
| Security & WCAG 2.2 AA accessibility audit (`REL-002`) | `tests/Security/SecurityAndAccessibilityAuditTest.php` + `tests/E2E/accessibility-audit.spec.mjs` + `docs/SECURITY_AND_ACCESSIBILITY_AUDIT.md` | v1.0 | Security & UI leads |
| Shared hosting & Lighthouse benchmarks (`REL-003`) | `tests/Integration/BenchmarksAndLighthouseTest.php` + `tests/E2E/lighthouse-budgets.spec.mjs` + `docs/BENCHMARKS_AND_LIGHTHOUSE.md` | v1.0 | Performance & UI leads |
| Load tests | load-test harness (`PERF-006`) | v1.0 | Performance workstream lead |
| OWASP ZAP baseline | ZAP, authorized test environment only | v1.0 | Security workstream lead |
| SBOM and signed artifact | release tooling | v1.0 | Founder (release policy) |

**The coding-standard choice is PHP_CodeSniffer with PSR-12**, settled here because `TEST-001` (#17) needs a named tool. PSR-12 is itself a PSR, so it matches the PSR-first interoperability baseline in [ADR 0004](adr/0004-framework-architecture.md) D10, and one tool covers both the standard and, later, the PSR-4 and namespace checks that `validate_architecture.py` currently approximates. It is a development dependency only; the runtime dependency floor is unaffected.

## What CI runs now

`Foundation checks` runs one `validate` job: backlog graph, Spec Kit parity, architecture boundaries, PHP syntax and the Composer manifest. `Security checks` runs five jobs: `Secret scan` (gitleaks), `Workflow lint` (actionlint), `Repository policy` (commit-pinned actions and no committed environment files), `Python static analysis` (bandit) and `Dependency review`.

Every one of those jobs runs on every pull request, which is what lets [GitHub setup](GITHUB_SETUP.md) require them. `Dependency review` and the Composer audit do nothing until `composer.lock` exists: their green means "no lockfile yet", not "dependencies were reviewed". None of these gates is a required check until branch protection is configured per [GitHub setup](GITHUB_SETUP.md); without that, a red gate is advisory.

## Architecture gates

Static boundary checks fail CI if `app/Contracts` imports anything internal, `app/Core` imports `app/Modules` or `extensions/`, a module imports `app/Core` concrete classes or a sibling module's internals, or an extension imports internal code. Every interface in `app/Contracts/` ships a contract test suite, and `ArtifactCompiler` determinism and cycle-detection tests run on every build. See [framework architecture](FRAMEWORK_ARCHITECTURE.md) and [ADR 0004](adr/0004-framework-architecture.md).

## Performance gates

CI runs the benchmark harness on fixed fixtures and fails on a regression beyond tolerance (p95 wall time, query count, peak memory, response bytes). Every page declares a query budget and a cached path must issue zero queries. Stage budgets and the shared-hosting baseline are in [framework performance](FRAMEWORK_PERFORMANCE.md); extensions are measured with the same gate when enabled. See `PERF-006` and `PERF-007`.

## Security evidence

Every control in [security requirements](SECURITY_REQUIREMENTS.md) needs a negative test that fails closed — a test that only proves the happy path does not satisfy SEC-J-01. Security tests belong beside the behaviour they guard, name the control ID they cover, and are listed in a mapping table that the release checklist checks.

## Authentication and mail gates

Contract and negative tests cover `SecretBox` (tampered ciphertext, mismatched AAD, key rotation), `TotpVerifier` (replay within time step, out-of-window codes, throttling), `PasskeyVerifier` (wrong origin, wrong RP ID, replayed challenge, missing `UV`, regressed `sign_count`), `pending_mfa` session isolation, single-use hashed recovery/reset tokens, and `EmailMessage`/`MailTransport`/`Mailer` (`CR`/`LF` header injection, missing/invalid `STARTTLS` certificate, metadata/private SMTP host rejection, secret redaction in logs/dead-letter queues, and email-bombing rate caps). See [authentication](AUTH.md) and [mail](MAIL.md).

## SEO gates

CI validates sitemaps against the sitemaps.org XSD and feeds against RFC 4287; JSON-LD parses and its required properties match visible content; Open Graph and Twitter tags are asserted per page type; Markdown snapshots are deterministic with absolute links and no raw HTML; `llms.txt` format and links are checked; canonical and `hreflang` reciprocity plus `noindex` placement are asserted. Leakage tests prove drafts, private questions and permission-gated content never appear in any artifact. See [SEO](SEO.md) and SEO-002 through SEO-009.

## Localization gates

Contract tests cover `Translator`, `LocaleResolver` and `CatalogueLoader`; per-locale unit tests cover plural categories, selects, number and date patterns and the fallback chain. Negative tests cover unknown and disabled locales, malformed and oversized `Accept-Language`, CRLF injection, missing keys, malformed ICU patterns and bidi controls in input. CI renders every default message under pseudo-localization at 40% expansion, enforces 100% default-locale completeness, and runs RTL snapshots plus hreflang reciprocity. See [localization](I18N.md) and I18N-002 through I18N-011.

## Release gate

A release requires every gate required at its milestone to pass, no unresolved high or critical security finding, documented performance evidence from a named environment, accessibility validation, a signed artifact, an SBOM, tested backups and maintainer approval. A release with a waived control records the reason, owner and expiry in the release checklist. Release policy belongs to the founder ([GOVERNANCE.md](../GOVERNANCE.md)).

## Cross-database and shared-host integration (`REL-001`)

`Foundation checks` runs the `Integration (mysql-8.4)` and `Integration (mariadb-10.11)` matrix jobs on every push to `main` and every pull request (`fail-fast: false`, never skipped). Each job boots PHP 8.5 with the reference shared-host baseline (`opcache.enable=1`, `opcache.memory_consumption=128`, `opcache.max_accelerated_files=10000`, `opcache.interned_strings_buffer=8`, `opcache.validate_timestamps=1`, `opcache.jit=off`, `memory_limit=128M`, required extensions `pdo_mysql`, `sodium`, `openssl`, `mbstring`, `dom`, `zip`, and no APCu or Redis), asserts the profile, and runs the full PHPUnit suite including `tests/Integration/ReleaseProfileTest.php` and `tests/Integration/Database/InstallPublishUpdateEndToEndTest.php` (installation → publishing → backup → signed atomic update). Any failure on either engine blocks the release.

To reproduce locally against MySQL 8.4 or MariaDB 10.11:

```bash
docker run --rm -e MYSQL_ROOT_PASSWORD=qa -e MYSQL_DATABASE=qa -p 3307:3306 mysql:8.4
# or: docker run --rm -e MYSQL_ROOT_PASSWORD=qa -e MYSQL_DATABASE=qa -p 3307:3306 mariadb:10.11
QA_DB_DSN='mysql:host=127.0.0.1;port=3307;dbname=qa;charset=utf8mb4' \
  QA_DB_USER=root QA_DB_PASSWORD=qa QA_HOST_PROFILE=shared-reference \
  php vendor/bin/phpunit
```

## Security and accessibility audit (`REL-002`)

The v1.0 security review (mapping every `SEC-*` ID in [security requirements](SECURITY_REQUIREMENTS.md) to a named fail-closed negative test) and WCAG 2.2 AA audit (automated axe-core + DOM/XPath checks plus manual keyboard and screen-reader checklists) are recorded in [SECURITY_AND_ACCESSIBILITY_AUDIT.md](SECURITY_AND_ACCESSIBILITY_AUDIT.md) and enforced on every pull request by `tests/Security/SecurityAndAccessibilityAuditTest.php` (PHPUnit `Security` suite) and `tests/E2E/accessibility-audit.spec.mjs`.

## Shared hosting and Lighthouse benchmarks (`REL-003`)

Reference-environment and shared-host baseline benchmark results, compressed asset measurements, Lighthouse reports for the feed, question, search and topic pages, and documented misses/caveats are recorded in [BENCHMARKS_AND_LIGHTHOUSE.md](BENCHMARKS_AND_LIGHTHOUSE.md) and verified automatically by `tests/Integration/BenchmarksAndLighthouseTest.php` and `tests/E2E/lighthouse-budgets.spec.mjs`.
