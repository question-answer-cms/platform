# Roadmap

Milestones are dependency gates, not dates. Each one is a folder under [`specs/`](../specs/) and a milestone on the Colnera board; the task ledger is [`backlog/tasks.json`](../backlog/tasks.json). Security, performance, hosting feasibility and tests run from day one. Do not start blocked work.

| Milestone | Folder | Gate |
| --- | --- | --- |
| M0 | `001-m0-governance-and-contracts` | Charter, governance, ADRs and public contracts approved; hosting feasibility measured |
| v0.1 | `002-v01-core-framework-data-and-cache` | Test toolchain, compiled core, database, logging, cache and core localization |
| v0.2 | `003-v02-security-auth-mail-and-qa-core` | Authentication, MFA and passkeys, SSRF-safe egress, mail, the Q&A content model |
| v0.3 | `004-v03-public-ui-admin-search-and-seo` | Public UI, admin panel, search, SEO and agent representations |
| v0.4 | `005-v04-extensions-and-rest-api` | Extension SDK and REST `/api/v1` |
| v0.5 | `006-v05-installer-and-updater` | Browser installer, release ZIP and signed updater |
| v0.6 | `007-v06-optional-ai-and-mcp` | Optional AI gateway and MCP server, with their admin settings |
| v1.0 | `008-v10-release-readiness-and-audit` | Integration (formerly v0.7), alpha (v0.8) and beta (v0.9) feedback, audits, signed release |

The earlier plan listed v0.7 integration, v0.8 alpha and v0.9 beta as separate milestones; they are the `REL-001` to `REL-004` tasks of the v1.0 folder. A task's `**Needs:**` line names tasks of its own milestone and `**Builds on:**` names tasks of earlier ones, so a milestone opens once the milestones before it are done.
