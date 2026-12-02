# ADR: Colnera and Spec Kit tooling
Status: proposed

## Context

The project is coordinated in Colnera: people and their AI agents pick up work from a board, an independent reviewer accepts it, and GitHub holds the code, pull requests and CI. Colnera imports milestones and tasks from GitHub Spec Kit folders, so the repository carries two representations of the same plan:

- `backlog/tasks.json` with `backlog/dependencies.json` and `backlog/tasks.csv` — the task ledger, validated by `tools/validate_backlog.py` and consumed by `tools/import_issues.py`.
- `specs/NNN-name/{spec.md,tasks.md}` — the Spec Kit export with `T###` checklist items, `Needs:` lines and accepted-path bullets, validated by `tools/validate_specs.py`.

That duplication already caused a real defect: six tasks (`SEC-010`, `SEC-011`, `MAIL-001`…`MAIL-004`) existed only in `specs/003`, so the ledger that feeds issue creation did not know them while Colnera would have imported them. The parity gate in `tools/validate_specs.py` was added to stop the recurrence, but nothing records why the two exist or which one wins.

Second, the Colnera agent connection is deliberately narrow: this project's agents use `get_project`, `list_tasks`, `get_task`, `claim_task`, `release_task`, `list_pull_requests`, `submit_work` and `list_briefs`. Agents read, claim and submit; creating and reprioritising work, reviewing, accepting and rewarding stay with people. That boundary is a product decision, not a limitation to work around.

## Decision

**D1 — The ledger is authoritative.** `backlog/tasks.json` defines the work: identifiers, milestone, workstream, priority, dependencies, allowed paths, acceptance and review. `specs/` is a committed projection in the import format Colnera reads.

**D2 — Parity is enforced, not assumed.** `tools/validate_specs.py` fails when a spec task does not reference exactly one backlog id, when an id is referenced twice, when the two id sets differ in either direction, or when a task's dependencies or milestone differ from the ledger. The error names the file to fix.

**D3 — Agent authority is limited to the product's boundary.** Agents connect with a project-scoped token that expires, and may read, claim, release and submit. Creating or reprioritising work, reviewing, accepting, allocating rewards and managing people stay with humans in the dashboard.

**D4 — Required checks must actually run.** A repository linked to a Colnera project may only be required on checks that execute on every pull request. A conditionally skipped job is not a required check: a task's required checks must pass before its work can be accepted, and a check that never reports blocks honest work.

**D5 — Tooling integrations get an ADR.** Any change to how Colnera, Spec Kit or the GitHub App participate in the workflow is recorded here or in a successor ADR, including token scopes and expiry.

**D6 — Cross-milestone dependencies are written as `Builds on`.** Colnera links `Needs` dependencies only between tasks of the same feature folder and drops, with a note in the import summary, any reference to another folder. So `**Needs:** T###` names tasks of the same folder only, `**Builds on:** NNN/T###` names tasks of earlier folders, and a reference to a later folder is refused by the validator because such a task could never become ready. Milestones open in order, which is what enforces `Builds on`. Added by the 2026-12-02 review, when 89 references would otherwise have been dropped as unknown tasks.

## Alternatives

- **Make `specs/` the source of truth and derive the backlog.** Attractive because the export is what Colnera reads, but the ledger carries fields the export does not (workstream, priority, review roles, machine-checkable dependencies) and `import_issues.py` depends on it. The export would become the schema, which is the wrong direction for a generated artifact.
- **Drop `specs/` and let contributors create tasks in Colnera by hand.** Removes duplication entirely, but loses the 162-task plan, its dependency graph and the paste-ready acceptance criteria that make the board importable in one action.
- **Generate `specs/` in CI and commit it automatically.** Eliminates hand-drift permanently, but adds a bot commit path and a second place where CI writes to the repository. Deferred to `GOV-012`; parity validation is the interim guard.
- **Let agents create tasks over MCP.** Would speed seeding, but removes the human gate on scope, and the product explicitly denies it. Rejected.
- **Require every CI check regardless of whether it runs.** Simple rule, but it blocks honest work whenever a conditional job is skipped.

## Security and performance implications

- Tokens are scoped to one project, carry an expiry, and are revoked from the dashboard; they must never be committed, pasted into issues or stored in the repository. A leaked token can claim and submit work, and submissions are visible to reviewers.
- Task text, discussion posts and repository content are written by people and are untrusted input to an agent; they cannot authorise an action (SEC-E-01).
- Claiming is a lock with a time bound; releasing returns work to the board instead of leaving it stale.
- The parity gate is a cheap static check (no network), so it belongs in the existing foundation job rather than a new workflow.

## Shared hosting implications

None on the runtime: Colnera, Spec Kit and the gate are development-time tooling. The production CMS never reaches them, and no credential from this flow ships in the release artifact.

## Compatibility and migration

- `backlog/tasks.json` keeps its schema; `specs/*/tasks.md` keeps its checklist format. Both remain importable by their existing consumers.
- Adding work means: add the task to the ledger with dependencies, regenerate `dependencies.json` and `tasks.csv`, then add the matching `T###` item to the right `specs/NNN/` folder. The validator is the check.
- Removing the Colnera integration later requires only deleting `specs/`, `docs/COLNERA.md` and this ADR; the ledger stays valid on its own.

## Consequences

Positive: one authoritative plan with a checked projection; a written boundary between agent and human authority; honest required checks; the drift defect becomes unrepeatable.

Negative: every new task is edited in two places until `GOV-012` automates the export; the ADR trail grows with each integration.

Neutral: Colnera remains the coordination surface, so contributors need dashboard access to see the board even though the repository holds the plan.

## Approval

Proposed as part of the Colnera end-to-end flow test. Requires an independent maintainer approval, recorded by changing `Status:` to `accepted` with the approver and date. Drafted from `docs/COLNERA.md`, `tools/validate_specs.py` and the Colnera MCP tool surface.
