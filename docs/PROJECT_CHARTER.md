# Project charter

## Mission

QuestionAnswer is an open-source, self-hosted Q&A CMS engineered as high-trust knowledge infrastructure for humans and AI. It combines a lightweight compiled PHP 8.5 modular monolith with nested clarifications, editorial verification, built-in SEO and agent representations, and stable extension contracts.

## Goals

- **Zero mandatory external infrastructure:** Core operates without external AI providers, Node.js, Redis, APCu, Docker, SSH, or persistent background daemons in production.
- **Lightweight compiled modular monolith:** Own framework separated cleanly from CMS modules across four unidirectional layers (`Contracts` → `Core` → `Modules` → `Extensions`), reusing audited security primitives rather than reinventing cryptography or protocol parsers.
- **Server-rendered, accessible web UI:** Native HTML, CSS, and JavaScript with mobile-first progressive enhancement, accessible nested threads, editorial verification, citations, permissions, revisions, and structured data export.
- **Multilingual and machine-readable by design:** First-class localization, canonical `QAPage` SEO, Markdown and `llms.txt` agent views, REST API, and optional MCP — all projected from a single structured document model.
- **Database and runtime targets:** PHP 8.5 patch releases (`declare(strict_types=1);`) with MySQL 8.4 LTS and MariaDB 10.11 LTS, verified by cross-database compatibility testing.
- **Engineering discipline:** Every change requires automated positive and negative tests, up-to-date documentation, independent review, and explicit acceptance evidence.

## Non-goals

- **Not a hosted SaaS-only platform:** Self-hosting on ordinary infrastructure is a primary product contract, not an afterthought.
- **Not a general-purpose blog, forum, or wiki suite:** Features serve structured questions, verified answers, nested clarifications, and high-trust knowledge bases; unrelated CMS modules belong in optional extensions.
- **No mandatory heavy runtime stack:** Production deployments must never require Node.js, Docker, SSH shell access, Redis, Memcached, APCu, Elasticsearch, or dedicated queue workers.
- **No JS-only SPA shell:** Public reading and core Q&A workflows must remain server-rendered and progressively enhanced rather than dependent on client-side JavaScript bundles.
- **No unvetted runtime magic:** Avoid runtime reflection, directory scanning on the request path, or unapproved third-party framework lock-in.

## The shared-hosting promise

QuestionAnswer is built to install, run, and update reliably on ordinary commercial shared hosting:

- **PHP 8.5 + MySQL 8.4 LTS / MariaDB 10.11 LTS baseline:** Ships as an installable release ZIP containing production dependencies only (no development tooling on production).
- **Web-root isolation and fail-closed preflight:** Only `public/` is web-accessible; private configuration, compiled caches, uploads, and storage remain outside the web root, and the installer fails closed on unsafe hosts that expose private paths.
- **Deploy-time compilation and file-backed defaults:** Container wiring, routing, configuration, events, and templates compile at install/deploy time; file caching with atomic writes and stampede control is the default, with optional APCu or Redis acceleration.
- **Cron-optional background work:** Maintenance and queued mail run via cron when available or bounded opportunistic execution when cron is absent, never running unbounded work inside an HTTP request.
- **Browser installation and safe updates:** Includes a browser setup wizard with ownership proof and a signed atomic updater with backup and recovery.

## License and contribution model

- **License:** QuestionAnswer is licensed under the **Apache License 2.0 (`Apache-2.0`)**. [LICENSE](../LICENSE), [README.md](../README.md), and [composer.json](../composer.json) all declare `Apache-2.0`.
- **Contribution licensing (DCO 1.1):** Contributions are accepted under the **Developer Certificate of Origin (DCO) 1.1** rather than a separate CLA. Every commit must include a `Signed-off-by` trailer (`git commit -s`) as documented in [CONTRIBUTING.md](../CONTRIBUTING.md).

## Governance and decision authority

The founder approves the project charter, license, and release policy. Maintainers approve architecture, ADRs, protected merges, and releases as defined in [GOVERNANCE.md](../GOVERNANCE.md). Architectural decisions remain provisional until explicitly accepted in [docs/adr/](adr/).
