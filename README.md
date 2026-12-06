# QuestionAnswer

**Open-source knowledge infrastructure for humans and AI.**

QuestionAnswer is a planned self-hosted Q&A CMS with a lightweight compiled PHP 8.5 framework, nested questions, answers and clarifications, mobile-first progressive enhancement, extensions, REST and MCP — engineered to run reliably on ordinary shared hosting.

> [!NOTE]
> **Status: pre-alpha architecture and contracts foundation.** No CMS runtime is implemented yet; do not deploy this repository as a CMS. Today it contains the governance and security baseline, 6 architectural specifications and proposed ADRs, all 17 `app/Contracts/` packages (`61` PHP 8.5 interfaces & immutable DTOs), the full `Core`/`Modules`/`config`/`resources/lang/en` scaffold, 8 Colnera-ready GitHub Spec Kit milestones (`162` tasks), and automated CI/security/boundary checks.

---

## Key goals & hosting baseline

- **PHP 8.5 strict types (`~8.5.0`)** with MySQL 8.4 LTS and MariaDB 10.11 LTS.
- **Ordinary shared hosting first:** no mandatory Node, Redis, APCu, Docker, SSH, or persistent worker daemon on production. Installable release ZIP, browser wizard with ownership proof, and signed atomic updater with backup/recovery.
- **Compiled modular monolith:** four unidirectional layers (`Contracts` / `Core` / `Modules` / `Extensions`) with deploy-time compiled container, route table, config, events and templates — zero runtime reflection or directory scanning.
- **Shared-hosting performance budgets:** `≤ 1.5 ms` cached CPU, `≤ 20 ms` uncached CPU, `≤ 8` queries, and `≤ 8 MB` memory on stock OPcache; Lighthouse 100 in four categories is an aspirational reference-environment target, not a guarantee.
- **Modern security & communications:** OWASP ASVS 5.0 L2+ target, three-state sessions (`anonymous` / `pending_mfa` / `authenticated`), step-up re-authentication, RFC 6238 TOTP, WebAuthn/FIDO2 passkeys & hardware keys, versioned AEAD `SecretBox`, and queued authenticated TLS/STARTTLS SMTP with optional DKIM.
- **Built-in SEO & agent readability:** one structured document model rendered to server-rendered HTML, `.md` Markdown, `llms.txt`, JSON-LD (`QAPage`), Atom 1.0 / JSON Feed 1.1, streamed gzip XML sitemaps, and 1200×630 social cards — never scraping HTML.
- **Multilingual by design:** allow-listed BCP 47 locales, OPcache-friendly PHP-array ICU catalogues, translation groups with four-eyes review, RTL/bidi safety, and data-only language packs.
- **Optional AI & MCP:** zero external AI required for baseline installs; public read-only MCP before scoped mutations.

---

## Architecture & ADRs

All ADRs are currently `Status: proposed` pending `M0` maintainer approval (`GOV-004`, `GOV-008`, `GOV-011`).

| Area | Specification | ADR | Highlights |
| --- | --- | --- | --- |
| **Core Framework** | [FRAMEWORK_ARCHITECTURE.md](docs/FRAMEWORK_ARCHITECTURE.md) | [ADR 0004](docs/adr/0004-framework-architecture.md) | 4 unidirectional layers, dual-phase build/request lifecycle, pre-boot L1 cache, 12-stage middleware pipeline, shared Web/REST/MCP/CLI spine |
| **Performance** | [FRAMEWORK_PERFORMANCE.md](docs/FRAMEWORK_PERFORMANCE.md) & [PERFORMANCE.md](docs/PERFORMANCE.md) | [ADR 0003](docs/adr/0003-performance-architecture.md) | Compiled artifacts, shared read-model projections, 6-layer cache (`L0`–`L5`), invalidation bus, single-flight stampede locks, CI benchmark gates |
| **Localization (i18n)** | [I18N.md](docs/I18N.md) | [ADR 0001](docs/adr/0001-localization.md) | BCP 47 allow-list, PHP-array ICU catalogues, unprefixed default + prefixed alternates, translation groups & stale detection, XLIFF 2.0, data-only packs |
| **SEO & Agent Views** | [SEO.md](docs/SEO.md) | [ADR 0002](docs/adr/0002-seo-and-agent-representations.md) | Single block model -> HTML, `.md`, JSON-LD, Atom/JSON feeds, streamed sitemaps, `llms.txt`, social cards, public-only leakage boundary |
| **Auth, 2FA & Passkeys** | [AUTH.md](docs/AUTH.md) | [ADR 0005](docs/adr/0005-authentication-mfa-passkeys.md) | Three-state sessions, step-up sudo, TOTP with replay floor, WebAuthn/FIDO2 passkeys (`ES256`/`EdDSA`/`RS256`), hashed recovery/reset tokens, `SecretBox` AEAD |
| **Mail & Secure SMTP** | [MAIL.md](docs/MAIL.md) | [ADR 0006](docs/adr/0006-mail-and-smtp.md) | `Mailer`/`MailTransport` contracts, implicit TLS `465` / mandatory `STARTTLS` `587`, CRLF & SSRF guards, optional DKIM, prioritized async DB queue |

Additional foundation docs: [PROJECT_CHARTER.md](docs/PROJECT_CHARTER.md) · [ARCHITECTURE.md](docs/ARCHITECTURE.md) · [DESIGN_SYSTEM.md](docs/DESIGN_SYSTEM.md) · [EXTENSIONS.md](docs/EXTENSIONS.md) · [API_MCP_AI.md](docs/API_MCP_AI.md) · [INSTALL_UPDATE.md](docs/INSTALL_UPDATE.md) · [ROADMAP.md](docs/ROADMAP.md) · [TESTING.md](docs/TESTING.md).

---

## Repository structure

```text
app/
  Contracts/                   # All 17 public contract packages (61 PHP 8.5 files, zero internal deps)
    Auth/ Cache/ Config/ Container/ Content/ Database/ Events/ Extension/
    Http/ Jobs/ Localization/ Logging/ Mail/ Rendering/ Security/ Seo/ Validation/
  Core/                        # 17 planned framework subsystem directories (depends only on Contracts)
  Modules/                     # 15 planned CMS domain & delivery modules (depend only on Contracts)
config/                        # Baseline PHP config templates compiled at deploy/install time
resources/
  lang/en/                     # Default English ICU catalogues (default, admin, validation, mail, installer, mcp)
  views/ assets/               # Planned SSR templates and native CSS/JS/SVG assets
public/                        # Web root (public/assets/ only; private files stay outside)
specs/                         # 8 GitHub Spec Kit milestones (162 tasks) that Colnera imports as its board
docs/                          # Architecture, security, performance, i18n, SEO, auth, mail, ADRs 0001–0007, reviews/
backlog/                       # Authoritative task ledger (JSON, CSV and dependency export) that specs/ projects
tests/                         # Unit, Contract, Architecture, Integration, Security, Performance, E2E
tools/                         # Validators (validate_architecture.py, validate_specs.py, validate_backlog.py)
.github/workflows/             # Foundation checks (ci.yml) and Security checks (security.yml)
```

---

## Contributing with Colnera & AI agents

QuestionAnswer is planned and built on [Colnera](docs/COLNERA.md): every task below is a card on the project's Colnera board, and people and their AI agents claim, build and submit them as GitHub pull requests.

### From task to merged pull request

1. **Find a ready task.** On the Colnera board, or through Colnera's MCP server with `list_tasks` and `get_task`. A task is ready when everything under its `**Needs:**` line is done; `**Builds on:**` names work from earlier milestones, which is finished before a milestone opens.
2. **Claim it** in Colnera (`claim_task`), so nobody else starts it. Hold one task at a time.
3. **Branch** from `main` as `task/<id>-<slug>`, stay inside the task's **Allowed paths**, and build it test-first against its **Done when** criteria.
4. **Run the local checks** below and open a pull request with the template filled in: the task ID, the commands you ran and their real output.
5. **Submit** the pull request on the task in Colnera (`submit_work`). An independent reviewer checks the criteria and the CI results, then accepts it or asks for changes in the same pull request. Nobody merges their own work.
6. **Stuck?** Release the task (`release_task`) with a note on where it stands, so someone else can continue.

Your agent gets this repository's [AGENTS.md](AGENTS.md) from Colnera (`get_project`, under "Repository instructions") and reads it again from your checkout; [CLAUDE.md](CLAUDE.md) points Claude Code at the same file. Maintainers set up the link as described in [docs/GITHUB_SETUP.md](docs/GITHUB_SETUP.md) and [docs/COLNERA.md](docs/COLNERA.md).

### Good first tasks

Each is small, self-contained and marked **Good first task** in its description:

| Task | What | Ready after |
| --- | --- | --- |
| `T162` (`GOV-012`) | Generate `specs/*/tasks.md` from the ledger, in standard-library Python | nothing — ready now |
| `T161` (`TEST-001`) | Add PHPUnit, PHPStan and a CI test job | `T006` testing gates |
| `T022` (`CORE-007`) | Input validation rules with plain unit tests | `T016` bootstrap |
| `T033` (`DB-005`) | Query profiler decorator over the `Connection` contract | `T029` PDO connection |
| `T046` (`I18N-002`) | Locale negotiation as a pure function with listed negative cases | `T013`, `T017`, `T018` |

The M0 tasks (`T001`–`T015`) are decision records: a contributor drafts the change, and a maintainer's approval in review is what completes them.

### GitHub Spec Kit milestones (`specs/`)

Each `specs/NNN-name/` folder becomes a Colnera milestone and each unticked `- [ ] T###` line a draft task. The indented bullets are its description: **Done when** (acceptance criteria), **Allowed paths**, **References**, **Needs** (same-milestone dependencies, which Colnera links on the board) and **Builds on** (earlier milestones). See [docs/COLNERA.md](docs/COLNERA.md#github-spec-kit-layout-specs).

| Milestone folder | Scope | Tasks |
| --- | --- | --- |
| [001-m0-governance-and-contracts](specs/001-m0-governance-and-contracts/tasks.md) | Charter, governance, ADRs `0001`–`0007`, public contracts, spec export tooling | 16 |
| [002-v01-core-framework-data-and-cache](specs/002-v01-core-framework-data-and-cache/tasks.md) | Test toolchain, compiled core framework, PDO/migrations, logging, cache, core i18n, benchmarks | 35 |
| [003-v02-security-auth-mail-and-qa-core](specs/003-v02-security-auth-mail-and-qa-core/tasks.md) | Auth, 2FA/TOTP, WebAuthn passkeys, `SecretBox`, SSRF-safe egress, TLS SMTP mail, Q&A core and projections | 32 |
| [004-v03-public-ui-admin-search-and-seo](specs/004-v03-public-ui-admin-search-and-seo/tasks.md) | Search, accessible SSR UI, Admin panel and diagnostics, SEO/sitemaps/feeds/Markdown/`llms.txt` | 30 |
| [005-v04-extensions-and-rest-api](specs/005-v04-extensions-and-rest-api/tasks.md) | Extension SDK/lifecycle, language packs, cost gate, REST `/api/v1` | 16 |
| [006-v05-installer-and-updater](specs/006-v05-installer-and-updater/tasks.md) | Shared-hosting browser installer, release ZIP, signed atomic updater | 13 |
| [007-v06-optional-ai-and-mcp](specs/007-v06-optional-ai-and-mcp/tasks.md) | Optional AI drafts/citations, read-only and scoped-write MCP server, their admin settings | 13 |
| [008-v10-release-readiness-and-audit](specs/008-v10-release-readiness-and-audit/tasks.md) | Cross-DB integration, security/a11y/SEO/i18n/Lighthouse audits, alpha/beta, signed release | 7 |

---

## Local checks & CI

Every pull request runs two GitHub Actions workflows with read-only default permissions and full 40-character commit-SHA action pins:

- **Foundation checks** ([ci.yml](.github/workflows/ci.yml)): backlog dependency validation (`tools/validate_backlog.py`), Spec Kit milestone & dependency validation (`tools/validate_specs.py`), four-layer architecture & PSR-4 boundary validation (`tools/validate_architecture.py`), PHP 8.5 syntax lint (`php -l`), and strict Composer validation/audit. A second job, **Tests and static analysis**, installs the locked dependencies and runs the PHPUnit suites, PHPStan at level 8 and PHP_CodeSniffer against the PSR-12 standard.
- **Security checks** ([security.yml](.github/workflows/security.yml)): `gitleaks` secret scanning, `actionlint` workflow linting, commit-SHA pinning & no-`.env` policy checks, `bandit` static analysis on `tools/`, and lockfile-gated dependency review. Dependency review needs the repository's **dependency graph** setting; when that is off, the job probes the API, emits a warning naming the setting, and leaves `composer audit --locked` in Foundation checks as the dependency vulnerability gate. Enabling the setting in Settings → Code security and analysis restores the full review with no code change.

Run the local checks before opening a PR:

```bash
composer install
find . -type f -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -r -n1 php -l
composer validate --strict
python3 tools/validate_backlog.py
python3 tools/validate_specs.py
python3 tools/validate_architecture.py
php vendor/bin/phpunit
php vendor/bin/phpstan analyse
php vendor/bin/phpcs --standard=PSR12 --warning-severity=0 app tests
```

---

## Security

Report vulnerabilities privately through [SECURITY.md](SECURITY.md) — never in a public issue, pull request, or task board comment.

- **Controls & negative-test gates:** [docs/SECURITY_REQUIREMENTS.md](docs/SECURITY_REQUIREMENTS.md) (`SEC-A`–`SEC-J`)
- **Trust boundaries & abuse cases:** [docs/THREAT_MODEL.md](docs/THREAT_MODEL.md) (`B1`–`B10`, 21 abuse cases)
- **Deployment baseline:** [docs/HARDENING.md](docs/HARDENING.md) (§1–§12)

## License

QuestionAnswer is licensed under the **Apache License 2.0 (`Apache-2.0`)**. See [LICENSE](LICENSE). Contributions require DCO 1.1 sign-off as described in [CONTRIBUTING.md](CONTRIBUTING.md).
