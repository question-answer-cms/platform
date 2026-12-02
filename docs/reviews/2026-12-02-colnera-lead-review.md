# Architecture, design and plan review — 2 December 2026

Reviewer: Colnera's engineering lead, at the founder's request, before QuestionAnswer becomes the first project published on Colnera. Scope: the repository at `0f3ebec`. That covers the docs, the ADRs, the eight Spec Kit milestones, the backlog ledger, `app/Contracts`, the validators and the workflows. No runtime code exists yet, so this reviews the design and the plan, not an implementation.

## Verdict

**The design is sound, but the plan was not ready to import.** The architecture suits ordinary shared hosting: a small compiled framework, contracts first, one authorization and projection spine for every surface, and a security baseline written before the code. A few designs would have broken on real hosts; they are fixed below.

The plan was the weak part. Its milestones would have imported into Colnera with all 89 cross-milestone dependencies dropped. 112 of the 159 tasks had the same generated acceptance sentence. Most workstreams were serial chains that let only one contributor work at a time. All three are fixed, and the plan now imports with no skipped items.

Three larger questions are left for the owner (see [Recommendations](#recommendations-for-the-owner)): whether to merge the content modules, which audited libraries to allow, and what to cut from v1.0.

## Findings

### Critical

1. **Cross-milestone dependencies would not import.** Colnera links `Needs` only between tasks of the same feature folder. 89 references pointed at other folders without a prefix, so the import would have dropped every one and reported each as an unknown task (verified with Colnera's own parser: 159 drafts, 89 skipped). Fixed in `8783132`.
2. **Seven dependencies pointed at later milestones**, so those tasks could never become ready: `T038 → T093`, `T044 → T053`, `T099 → T118/T124/T146/T152` and `T125 → T147`. Fixed in `8783132`.

### High

3. **Generic acceptance criteria.** 112 tasks said only "Deliver X within approved contracts; add positive and failure tests; …", and the eleven M0 tasks all shared "Maintainer-approved written specification". With that text, neither an agent nor a reviewer can tell when a task is done, and this project is meant to show how review works. Fixed in `67d690a`.
4. **Artificial serial chains.** Each workstream was chained in list order: validation waited for middleware, the job scheduler for localization, MFA for upload guards, the PWA for dialogs. Only one task per workstream was ever claimable, and the critical path ran through 36 tasks. Fixed in `0bd7ebb`: it is now 26 tasks, with several tasks ready at once in each milestone.
5. **No task built the SSRF-safe `OutboundHttpClient`** before MCP-005 in v0.6, yet SMTP (v0.2), IndexNow (v0.3), webhooks (v0.4) and the AI gateway depended on it. Added as `T160`/`SEC-012` in v0.2 (`0bd7ebb`).
6. **No task added the test toolchain.** Every task demanded tests, but nothing added PHPUnit, PHPStan or a CI test job. Added as `T161`/`TEST-001` (`0bd7ebb`).
7. **The token-scope check could be skipped.** `Authorizer::allows(..., ?string $requiredScope = null)` left the scope to the caller, so a call that forgot it bypassed SEC-B-02. Scopes are now resolved from a compiled ability map, and unmapped abilities are denied to token actors (`9a2d816`).
8. **Publishing compiled artifacts wasn't atomic on shared hosts.** The plan renamed a staging directory over a live one, which is not atomic and fails on POSIX. It also assumed `opcache_reset()`, which shared hosts often restrict through `opcache.restrict_api`. Builds now go to versioned directories behind one pointer file (`937a421`).

### Medium

9. **Tag invalidation used a tag → keys index.** On a file cache that index is rewritten by every concurrent write and loses updates. Changed to tag versions; `invalidateTags()` now returns `void` (`9a2d816`, `937a421`).
10. **Nested threads made the cache key stale.** A question's projection holds its whole thread, but its key used the question's own revision hash, so a new answer would not change it. Votes, on the other hand, would have invalidated every artifact. Now a thread version is used, counters live in a short-TTL fragment, and the thread loads with one query on `root_id` (`9a2d816`, `937a421`).
11. **Queued mail stored reset links in plain text** in the jobs table, contradicting MAIL.md. On a quiet host without cron, a reset email could also wait for the next visitor. Messages are now stored encrypted and purged on delivery, and high-priority mail is tried after the response flush (`9a2d816`, `937a421`).
12. **CSRF on cached pages.** Anonymous forms need a token, and the page cache serves anonymous traffic. This is now explicit: a private pre-session for anonymous forms, and no token in any cached page (`9a2d816`, `937a421`).
13. **Rate limiting ran before authentication**, so the per-actor limits it promised could not work. The order is swapped (`937a421`).
14. **Threat model gaps:** installer takeover, writable application code and included compiled PHP, page-cache poisoning through unkeyed headers, update freeze attacks, and the site's content as instructions to other agents. Added as abuse cases 17–21, with an expiry requirement in SEC-G-02 (`96d8729`).
15. **The four content modules can't work as separate modules.** Questions, Answers, Clarifications and Comments may not import each other, yet they share one node table, one thread invariant and cross-type transactions. Every `QA-*` task lists all four as allowed paths. Recorded as open decision 6 in ADR 0004 (`937a421`); the decision is the owner's.
16. **Contradictions between documents.** PERFORMANCE.md gave two sets of budgets (20/150 ms and 1.5/20 ms). HARDENING's OPcache advice contradicted itself. MAIL.md gave a `MailReceipt` return type the contract doesn't have. AGENTS.md and COLNERA.md said Colnera doesn't read `AGENTS.md`, but it does. The ROADMAP's v0.7–v0.9 milestones don't exist in `specs/`. Several allowed paths named directories that don't exist. All fixed (`0bd7ebb`, `937a421`, `d9241ef`).

### Low

17. **The action-pin policy accepted floating refs** such as `@stable` or `@v1.2`. It now requires a 40-character SHA (`baad1e6`).
18. **`CORE-012` duplicated `I18N-002`/`I18N-003`.** It is now the pipeline integration task (`0bd7ebb`).
19. **The validator checked only that task IDs matched the ledger**, not dependencies or milestones, so drift could still reach the import. It now checks both (`8783132`).
20. **ADR 0007 quoted details of Colnera's private implementation** (an environment variable name and an issue number). Removed (`d9241ef`).

## What changed

| Commit | Change |
| --- | --- |
| `8783132` | Cross-milestone dependencies as `**Builds on:** NNN/T###`; forward dependencies removed by moving `LOG-005` to v0.3 and `ADMIN-007` to v0.6; the validator enforces this, plus dependency and milestone parity with the ledger |
| `0bd7ebb` | 69 tasks rewired to their real dependencies; `SEC-012`, `TEST-001` and `GOV-012` added; allowed paths fixed |
| `67d690a` | `**Done when:**` acceptance criteria for every task, in the ledger and the export; five good first tasks marked |
| `9a2d816` | Contract fixes: `Authorizer`, `TaggedCache`, `ReadProjection`, `Mailer`, `CsrfTokenManager` |
| `937a421` | Architecture docs: build publishing, middleware order, tag versions, nested threads, budgets, hardening, ADR 0004 open decision 6 |
| `96d8729` | Threat model abuse cases 17–21; SEC-G-02 metadata expiry |
| `baad1e6` | CI: full-SHA action pins |
| `d9241ef` | README contribution path and good first tasks, AGENTS.md, COLNERA.md, GITHUB_SETUP.md, ROADMAP.md, ADR 0007 D6 |

**Checks at the final commit:**

- `python -I tools/validate_specs.py`: 162 tasks, an acyclic graph, and parity on IDs, dependencies and milestones.
- `python -I tools/validate_backlog.py` and `python -I tools/validate_architecture.py` (74 PHP files): both pass.
- `php -l` on every PHP file and `composer validate --strict` (PHP 8.5.13 in Docker): both pass.

**Colnera import check:** Colnera's own `SpecKitTasks` parser and `Dependencies` resolver were run over `specs/`.

- At `0f3ebec`: 159 drafts, 164 dependency edges and 89 skipped.
- Now: 162 drafts, 194 dependency edges and **0 skipped**. Every task has a `**Done when:**` line, the longest title is 75 characters and the longest description 792 characters.
- No other framework's layout is detected. Avoid adding `backlog/tasks/*.md`, which would be detected as Backlog.md.

## Recommendations for the owner

These are product or direction calls, so they are not changed here.

1. **Merge the content modules** (ADR 0004 open decision 6). Engineering recommends one content (thread) module with sub-namespaces. Then split the `QA-*` tasks' allowed paths along those sub-namespaces, so parallel claims don't collide.
2. **Allow a few audited libraries** (ADR 0004 open decision 5, ADR 0005 open decision 1, ADR 0006 open decision 1). Hand-written WebAuthn (CBOR, COSE, attestation parsing), a native SMTP client and a hand-written HTML sanitizer are the riskiest code in the plan. An audited WebAuthn library, `symfony/mailer` or PHPMailer, an HTML sanitizer and a CommonMark parser all ship inside the release ZIP and need no service on the host. The charter already says to "reuse audited security primitives".
3. **Cut v1.0 down.** It is a CMS, a framework, an installer, an updater, an extension platform, a REST API, an MCP server and an AI gateway. Candidates to defer to v1.x: XLIFF exchange and the four-eyes translation workflow (`I18N-005`, `I18N-007`), DKIM signing (`MAIL-004`), IndexNow (`SEO-008`), generated social cards (`SEO-004`, keeping a static default), the PWA offline worker (`UI-006`), visual regression (`UI-008`), the debug toolbar (`LOG-004`), signed webhooks (`API-005`), AI duplicate/gap detection and semantic retrieval (`AI-005`, `AI-006`), scoped MCP writes and the outbound MCP client (`MCP-004`, `MCP-005`). The milestone order allows this: none of them blocks the installer or the updater.
4. **Write real Spec Kit specs.** Each `spec.md` is milestone metadata, not a specification: it has no user stories, acceptance scenarios or functional requirements, and there is no `plan.md`. Colnera imports only `tasks.md`, so the import works. But a showcase of the Spec Kit workflow would be stronger if at least `002` had a full `spec.md` and `plan.md` produced by `/speckit.specify` and `/speckit.plan`, with its tasks generated from them.
5. **Declare the hosting floor in `composer.json`** once `GOV-005` and `HOST-001` settle it: `ext-sodium`, `ext-openssl`, `ext-pdo_mysql`, `ext-mbstring`, plus `intl` as strongly recommended. The installer preflight and the platform requirements then agree.
6. **Keep performance claims honest in the README.** The 1.5 ms and 20 ms CPU figures are reference-environment targets. Lead with the shared-host wall-time budgets until `REL-003` has measured them.
7. **Approve M0 in order:** `T001` first, then the ADRs. Until ADRs 0001–0007 are accepted, every later milestone is blocked by design. `T162` (`GOV-012`) needs nothing, so it is the task a first contributor can take on day one.
8. **Mark security review on tasks.** Tasks whose ledger entry lists a security reviewer should say so in their Colnera description, or carry a label, so a reviewer can find them on the board.
