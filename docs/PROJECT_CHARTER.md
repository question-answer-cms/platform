# Project charter

QuestionAnswer is a self-hosted Q&A CMS for humans and AI: a knowledge base where questions, answers and nested clarifications stay authoritative, verified and exportable. This charter states what the project is for, what it deliberately does not do, and the hosting promise every design decision must respect. It is approved by `GOV-001`; the architectural decisions behind it are recorded in `docs/adr/`.

## Goals

- **A Q&A knowledge system, self-hosted.** Build a secure, fast, extensible, self-hosted Q&A CMS for humans and AI, with multilingual content, accessible nested threads, editorial verification, citations, permissions, revisions and data export.
- **No external AI or infrastructure required.** Core must operate without external AI or infrastructure; AI and MCP are optional additions, never prerequisites (`docs/API_MCP_AI.md`).
- **Own the framework, reuse the hard parts.** Own the framework, but reuse audited security primitives instead of writing new cryptography, password hashing, session or SMTP mechanics.
- **Small modular monolith.** Prefer a small modular monolith with server-rendered HTML, native CSS and JS, progressive enhancement, and stable extension contracts over a distributed system or a client-rendered application.
- **Evidence before acceptance.** Every change requires tests, docs, independent review and explicit acceptance evidence; no change is accepted on assertion alone.
- **Supported runtime.** PHP 8.5, with patch releases required. MySQL 8.4 LTS and MariaDB 10.11 LTS are the supported databases, subject to compatibility testing.

## Non-goals

The project does not claim, and will not build, the following. Each one is a boundary that keeps the security and hosting models honest.

- **Not a hosting service.** One deployment serves one organisation; multi-tenant isolation is not claimed unless a later ADR introduces it (`docs/THREAT_MODEL.md`).
- **Not a general-purpose CMS or social platform.** The scope is Q&A knowledge infrastructure, not a page builder, blogging engine, forum suite or social network.
- **Extensions are not a sandbox.** Extensions are trusted code that runs with the application's privileges; no isolation is claimed between them and the core (`docs/EXTENSIONS.md`).
- **No sandbox between PHP and the code it runs.** On shared hosting the application's own files are writable by the PHP user so the updater can replace them without SSH; any arbitrary file write is treated as code execution.
- **No claim of protection against a compromised host**, a malicious administrator, or physical access.
- **No offensive security testing.** The project defends its own surface and conducts none.
- **No long-running application runtimes.** RoadRunner, FrankenPHP worker mode and Swoole contradict the shared-hosting constraint and require an ADR to revisit (`docs/FRAMEWORK_PERFORMANCE.md`).
- **No bundled operator infrastructure.** TLS termination, host patching, database hardening and filesystem permissions remain the operator's responsibility; the project ships safe defaults and a checklist, not a managed platform.

## Shared-hosting promise

QuestionAnswer must install and run on ordinary shared hosting. This is a hard constraint, not a preference: a feature that cannot work there without the infrastructure listed below is out of scope until an ADR says otherwise.

- **No mandatory production services.** No mandatory Node, Redis, APCu, Docker, SSH, or persistent background daemon on production.
- **Deployable with a browser and a file manager.** An installable release ZIP, a browser installer with ownership proof, and a signed atomic updater with backup and recovery.
- **Predictable cost on stock hosting.** Documented performance budgets measured on stock OPcache; the numbers live in `docs/FRAMEWORK_PERFORMANCE.md`.
- **A safe filesystem layout.** Keep the public web root separate from private files, and fail closed on unsafe hosts.
- **Honest defaults.** Where the operator must act — TLS, host patching, permissions — the installer and the health pages say so plainly instead of implying the problem is already solved.

## Licensing

- **The project license is Apache-2.0.** `LICENSE` carries the full text; `README.md` and `composer.json` name the same license.
- **Contributions are accepted under the same license**, with a Developer Certificate of Origin sign-off on every commit. The mechanics are stated in `CONTRIBUTING.md`.

## Provisional decisions

- **Databases.** MySQL 8.4 LTS and MariaDB 10.11 LTS are proposed, subject to compatibility testing.
- **Architecture and security.** Decisions are provisional until approved in ADRs under `docs/adr/`; this charter does not approve them.
