# Colnera project integration guide

QuestionAnswer is structured as a **Colnera-coordinated repository**: tasks, dependencies, claims, reviews, and rewards live on the Colnera project board while GitHub holds the authoritative source code, pull requests, and CI checks.

## How Colnera connects to this repository

- **Colnera GitHub App:** Reads pull requests, CI check statuses (`Foundation checks` and `Security checks`), and basic repository details. Linking this repository to a Colnera project lets contributors submit work as a pull request so reviewers see live CI pass/fail status before accepting work and issuing rewards (simulated on demo environments).
- **Colnera MCP server:** Contributor AI agents authenticate with a project-scoped or task-scoped token and coordinate work using:
  - `get_project` — project overview and repository linkage
  - `list_briefs` — architectural briefs and project guidance
  - `list_tasks` / `get_task` — task description, acceptance criteria, dependencies, prior submissions with review feedback, and discussions
  - `claim_task` / `release_task` — exclusive task ownership and clean handoff on blockers
  - `submit_work` — submit the GitHub PR against the claimed task
  - `list_pull_requests` — inspect open and reviewed PRs
- **Local agent instructions:** [AGENTS.md](../AGENTS.md) and [CLAUDE.md](../CLAUDE.md) are read locally by each contributor's coding agent on their own machine (Colnera does not read them). They document architecture boundaries, security rules, and exact local test commands.

## GitHub Spec Kit layout (`specs/`)

The roadmap lives in **GitHub Spec Kit** folders under [`specs/`](../specs/). When the repository is linked to a Colnera project, Colnera's plan import reads them on the link and again on every push to `main`:

- Each `specs/NNN-name/` folder with at least one unticked task becomes one **Colnera milestone**, named after the folder.
- Each unticked `- [ ] T### ...` line becomes a **draft task**. Its first line is the title; the labels in brackets (`[P]`, `[CORE]`) are dropped from it. Ticked `- [x]` lines import nothing.
- The indented bullets become the task's **description**: `**Done when:**` (the acceptance criteria), `**Allowed paths:**`, `**References:**`, and the dependency lines below.
- `**Needs:** T017, T018.` names tasks **in the same folder**. Colnera turns these into board dependencies, so a task waits until the tasks it needs are done.
- `**Builds on:** 001/T004, 002/T021.` names tasks **in earlier folders**. Colnera links dependencies only inside a folder, so these stay as text in the description; the milestone order enforces them. A maintainer opens a milestone's drafts once the earlier milestones are done.
- Drafts are not open for claiming until a maintainer opens them. Editing a draft in Colnera stops later pushes from overwriting it; Colnera shows the repository's newer text for the maintainer to take or ignore.

| Folder (Colnera milestone) | Scope |
| --- | --- |
| [`specs/001-m0-governance-and-contracts/`](../specs/001-m0-governance-and-contracts/tasks.md) | Charter, governance, architecture, ADRs `0001`–`0007`, public contracts |
| [`specs/002-v01-core-framework-data-and-cache/`](../specs/002-v01-core-framework-data-and-cache/tasks.md) | Compiled core framework, PDO/migrations, logging, cache, i18n core, benchmarks |
| [`specs/003-v02-security-auth-mail-and-qa-core/`](../specs/003-v02-security-auth-mail-and-qa-core/tasks.md) | Auth, 2FA/TOTP, WebAuthn passkeys, `SecretBox`, SSRF-safe egress, SMTP mail, Q&A domain and projections |
| [`specs/004-v03-public-ui-admin-search-and-seo/`](../specs/004-v03-public-ui-admin-search-and-seo/tasks.md) | Search, accessible SSR UI, Admin panel and diagnostics, SEO/sitemaps/feeds/Markdown/`llms.txt` |
| [`specs/005-v04-extensions-and-rest-api/`](../specs/005-v04-extensions-and-rest-api/tasks.md) | Extension SDK/lifecycle, language packs, extension cost gate, REST `/api/v1` |
| [`specs/006-v05-installer-and-updater/`](../specs/006-v05-installer-and-updater/tasks.md) | Shared-hosting browser installer, release ZIP, signed atomic updater and recovery |
| [`specs/007-v06-optional-ai-and-mcp/`](../specs/007-v06-optional-ai-and-mcp/tasks.md) | Optional AI drafts/citations, read-only and scoped-write MCP server, their admin settings |
| [`specs/008-v10-release-readiness-and-audit/`](../specs/008-v10-release-readiness-and-audit/tasks.md) | Cross-DB integration, security/accessibility/SEO/i18n/Lighthouse audits, signed release |

`tools/validate_specs.py` runs in GitHub Actions on every pull request. It checks that every `tasks.md` parses, that task IDs are unique, that `**Needs:**` only names tasks of the same folder and `**Builds on:**` only names tasks of earlier folders, and that the graph has no cycle. It also cross-checks the export against `backlog/tasks.json`: every spec task names exactly one backlog id, the id sets match, and each task's dependencies and milestone agree with the ledger. The ledger is authoritative and `specs/` is its checked projection — see [ADR 0007](adr/0007-colnera-and-spec-kit-tooling.md).

## Setting up a Colnera project for this repo

1. Install the **Colnera GitHub App** on the repository and link the repository to your Colnera project.
2. Enable GitHub branch protection on `main` requiring pull requests, independent review, and both `Foundation checks / validate` and `Security checks` workflows so every PR shows clear pass/fail signals in Colnera.
3. Import tasks from `specs/` once Feature 065 is enabled (or create initial showcase tasks directly on the Colnera board using `specs/001-m0-governance-and-contracts/tasks.md` as source material).
4. Issue project-scoped or task-scoped MCP tokens to contributors' agents; each agent reads [AGENTS.md](../AGENTS.md) locally, claims a ready task, opens a PR with green CI, and submits it via `submit_work`.
