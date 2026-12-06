# Contributing

Read [PROJECT_CHARTER.md](docs/PROJECT_CHARTER.md), [ARCHITECTURE.md](docs/ARCHITECTURE.md), [FRAMEWORK_ARCHITECTURE.md](docs/FRAMEWORK_ARCHITECTURE.md), [GOVERNANCE.md](GOVERNANCE.md), [AGENTS.md](AGENTS.md), and [COLNERA.md](docs/COLNERA.md).

## The contribution flow

Everyone follows this one flow — a person alone, a person working with an agent, and an agent acting for a person. [AGENTS.md](AGENTS.md#2-colnera-mcp-workflow) states the same flow for coding agents, and the [pull request template](.github/pull_request_template.md) asks for the same evidence.

1. **Claim one ready task in Colnera.** Read it with `get_task` and confirm every task under its `Needs` and `Builds on` lines is done, then call `claim_task`. A task is ready when it is `open`. New here? Start with one marked **Good first task** in the [README](README.md#good-first-tasks).
2. **Branch from `main`** as `task/<id>-<slug>`, in an isolated checkout. Stay strictly inside the task's allowed paths.
3. **Implement and verify locally.** Write positive and negative tests, update the docs or ADR the change needs, and run the checks listed in [AGENTS.md](AGENTS.md#4-how-to-run-tests-and-checks-locally). Report the real commands with their real output; never invent a passing test.
4. **Open a pull request** with the template filled in, and wait for GitHub Actions CI to pass.
5. **Submit for independent review** with `submit_work`. The reviewer is a maintainer who did not write the work: they check the acceptance criteria and the CI results, then accept, request changes, or decline. Nobody merges their own pull request.

If you are blocked by conflicting ownership, a missing prerequisite, or an unapproved contract or dependency change, stop and call `release_task` with a handover note instead of retrying blindly.

## One task at a time

Hold one claim at a time, from `claim_task` until the task is accepted or you `release_task` it. Claiming ahead reserves work you are not doing yet and hides it from everyone else on the board. If you have to stop, release the task with a handover note rather than letting the claim lapse.

## AI-assisted and agent-authored contributions

An agent is welcome, and the person who connected it answers for what it submits. Disclose the assistance in the pull request body:

- **Authorship:** who wrote the change — a person, a person with an agent, or an agent acting for a person.
- **Agent and model:** the agent and the model used, as precisely as you know them.
- **Accountable person:** the person who read the diff and answers for it. Their `Signed-off-by` trailer is the DCO sign-off described below.

Disclosing an agent lowers no bar: the same tests, the same review, and the same acceptance criteria apply to assisted work.

## What an agent may never do

An agent may claim a task, implement it, and submit it for review. It may never:

- claim more than one task at a time, or claim a task whose `Needs` or `Builds on` are unfinished;
- approve, accept, decline or score anyone's work, including the work it submitted itself;
- merge a pull request, publish a release, or create a tag;
- change roles, permissions, branch protection, or any repository setting;
- read, print or commit production secrets, credentials, or signing keys;
- edit outside the claimed task's allowed paths, or disable or weaken a check to make a build pass;
- sign off the DCO in its own name — the accountable person signs;
- present its output as a person's own words, decisions or approval.

The person who connected the agent answers for anything on that list that the agent does.

## Licensing and Developer Certificate of Origin (DCO)

QuestionAnswer is licensed under the **Apache License 2.0** (`Apache-2.0`; see [LICENSE](LICENSE)). By contributing to this repository, you agree that your contributions are licensed under `Apache-2.0`. No separate Contributor License Agreement (CLA) is required.

All commits must be signed off under the **Developer Certificate of Origin (DCO) 1.1** (<https://developercertificate.org/>). Adding a `Signed-off-by` trailer certifies that you wrote the contribution or otherwise have the legal right to submit it under the project's Apache-2.0 license, and that you understand the contribution and sign-off are public and permanent in the repository history.

Sign off each commit using `git commit -s`:

```bash
git commit -s -m "Short summary of change"
```

This appends a trailer in the form:

```text
Signed-off-by: Your Name <your.email@example.com>
```

Use your real name or a consistent contributor identity and a reachable email address. For AI-assisted or agent-authored commits, the accountable person named in the pull request reviews the diff and provides the `Signed-off-by` sign-off; see [AI-assisted and agent-authored contributions](#ai-assisted-and-agent-authored-contributions).

## Security rules

Never commit credentials, tokens, private keys, or real user data, and redact them from logs, fixtures, PR descriptions, and task text. Pin every third-party workflow action to a full commit SHA — the policy job fails otherwise. Keep workflow token permissions least-privilege. Every security control you add or touch needs a fail-closed negative test (`SEC-J-01`), and any change to a trust boundary, entry point, outbound path, or credential type updates [the threat model](docs/THREAT_MODEL.md) in the same pull request. New runtime dependencies require justification and review; do not add one to solve a problem a few lines of code can handle. Report vulnerabilities privately through [the security policy](SECURITY.md), never in a public issue or task board comment.
