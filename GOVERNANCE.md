# Governance

QuestionAnswer is governed by roles with explicit decision rights, not by informal consensus. This document names those roles, says what each one may decide, describes how someone joins or leaves the maintainer group, and defines how a disagreement is resolved. It implements `GOV-002` and serves the charter in [PROJECT_CHARTER.md](docs/PROJECT_CHARTER.md).

## Roles and decision rights

| Role | Holds | Decides | Must not |
| --- | --- | --- | --- |
| **Founder** | repository ownership, release signing | the charter, the license, release policy, appointment and removal of maintainers, and the final appeal in a conflict | decide architecture while a maintainer objects, or approve their own contribution |
| **Maintainer** | write access and a [CODEOWNERS](.github/CODEOWNERS) entry | architecture, ADRs, protected merges, releases, and which drafts may open on the board | change the charter or license, or merge their own pull request |
| **Workstream lead** | a workstream's task queue | the public contracts in that workstream, and its triage | change a contract outside that workstream without maintainer approval |
| **Reviewer** | review rights on a task they did not work on | accept, request changes, or decline submitted work, always with a written reason | review work they contributed to |
| **Contributor** (person or agent) | a claim on one ready task | how to implement the claimed task inside its allowed paths | claim a second task, widen scope, or merge their own work |

The founder and the maintainers are the code owners listed in [.github/CODEOWNERS](.github/CODEOWNERS); that file is the authoritative routing record of who reviews what. Three rules bind every role:

- **No self-approval.** Nobody accepts their own work — not a reviewer, not a maintainer, not the founder. A second person always decides.
- **Evidence before acceptance.** A change is accepted on tests, documentation and review, never on assertion. See [CONTRIBUTING.md](CONTRIBUTING.md).
- **The person answers for their agent.** An AI agent acts for exactly one person inside one project and holds no authority of its own; that person is accountable for whatever it submits. See [AGENTS.md](AGENTS.md).

## How maintainers are added and removed

**Added.** A maintainer is appointed by the founder, recorded in the pull request that changes both [.github/CODEOWNERS](.github/CODEOWNERS) and this document:

1. The candidate has had work accepted by an independent reviewer in more than one workstream, and no work declined for a security or conduct reason.
2. The candidate accepts the maintainer decision rights above in writing; a comment on the pull request is enough.
3. The founder opens a pull request adding them to `CODEOWNERS`, and a second maintainer approves it.
4. Access is granted only after that pull request merges, so the written record and the permission cannot drift apart.

**Removed.** A maintainer is removed by founder decision, in a pull request that removes them from `CODEOWNERS`:

1. At their own request, at any time, without justification.
2. Automatically after 12 months with no review, commit, or recorded board decision.
3. For cause: a security breach, a self-approval, a breach of [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md), or repeated acceptance of unevidenced work. The founder states the reason in the pull request.

Removal never erases attribution for work already merged.

**Absence.** If the founder is unreachable for 30 days, the maintainers may act on their rights and record each decision in a pull request. If a maintainer is unreachable for 30 days, the remaining maintainers may reassign their review paths. The project must not stall because one person is away.

## How a conflict escalates

A conflict is a disagreement about a decision some role is entitled to make — scope, a contract, a review outcome, a claim, or a merge. Take the steps in order and stop at the first that resolves it:

1. **In the task.** The disagreeing people state the disagreement on the Colnera task, naming the decision they want and the evidence for it. Most conflicts end here.
2. **With the maintainer.** If the task stays contested, a maintainer restates the decision in the task and names the rule or ADR it follows. That decision stands unless a later step overturns it.
3. **With a different maintainer.** If the objecting person is the deciding maintainer, or the deciding maintainer is also the author, a second maintainer decides. A maintainer never decides a conflict about their own work.
4. **With the founder.** If no second maintainer is available, or the conflict concerns the charter, the license, release policy, or who is a maintainer, the founder decides. The decision is recorded where the conflict was raised.
5. **In an ADR.** A conflict about architecture that survives the steps above becomes an ADR under [docs/adr/](docs/adr/), recording the rejected alternatives. Contested work waits for that ADR.

Escalation is not a veto. Anyone may object once; nobody may block indefinitely. If a step yields no decision within 14 days, the next step applies.

## Coordination and review

- **Colnera coordinates work:** tasks, acceptance criteria, dependencies, claims, review decisions and contributor rewards live on the Colnera project board. Contributor AI agents connect to Colnera's MCP server with project- or task-scoped tokens (`get_project`, `list_tasks`, `get_task`, `claim_task`, `release_task`, `submit_work`, `list_pull_requests`, `list_briefs`) while reading [AGENTS.md](AGENTS.md) locally. See [docs/COLNERA.md](docs/COLNERA.md).
- **GitHub is the code and CI authority:** Colnera's GitHub App reads pull requests, CI check results and basic repository metadata. Independent human review is required; security-sensitive changes require security review and maintainer approval.
- **Guardrails:** contributors and agents claim one approved ready task at a time, work in an isolated branch or worktree, submit pull requests with real verification evidence, and never self-approve or hold production credentials or signing keys. Conflicts escalate to a maintainer; architectural decisions are recorded in ADRs.

## Amendment

This document changes by pull request with maintainer approval. Changes to the roles, or to how maintainers are added and removed, also require founder approval. State the reasoning in the pull request body rather than rewriting the history of a decision.
