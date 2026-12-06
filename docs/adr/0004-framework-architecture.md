# ADR: Core framework architecture and module boundaries
Status: accepted — decisions resolved under `GOV-004` on 2026-12-06; approval recorded in the pull request that merged this ADR.

## Context

[ARCHITECTURE](../ARCHITECTURE.md) outlines a request flow, directory layout and a rule to approve public contracts before parallel coding (`GOV-004`, `GOV-011`), while ADRs [0001](0001-localization.md), [0002](0002-seo-and-agent-representations.md) and [0003](0003-performance-architecture.md) specify localization, SEO/agent representations and performance compilation mechanics. What is still missing is the unifying framework architecture that defines exact dependency rules between `Contracts`, `Core`, `Modules` and `Extensions`, how build-time compilation fits with the request lifecycle, how Web/REST/MCP/CLI share one authorization and projection spine, and which contract packages must be frozen before `v0.1` (`CORE-001`–`CORE-013`, `DB-001`–`DB-005`, `CACHE-001`–`CACHE-007`) starts in parallel.

Without an explicit boundary model, modular monoliths collapse into cross-module coupling, framework classes leak CMS domain assumptions, and REST/MCP surfaces duplicate or bypass web authorization and visibility rules.

Constraints: PHP 8.5 strict types on ordinary shared hosting, no mandatory Node/Redis/APCu/Docker/SSH/worker daemon, release ZIP deployment, OWASP ASVS 5.0 L2+ controls ([SECURITY_REQUIREMENTS](../SECURITY_REQUIREMENTS.md)), and the stage CPU budgets in [FRAMEWORK_PERFORMANCE](../FRAMEWORK_PERFORMANCE.md).

## Decision

**D1 — Four unidirectional dependency layers.** `app/Contracts` depends on nothing internal; `app/Core` depends only on `app/Contracts`; `app/Modules/*` depend only on `app/Contracts` (never on `app/Core` concrete classes and never on another module's internals); `extensions/*` depend only on `app/Contracts`. Enforced in CI by static architecture boundary checks.

**D2 — Dual-phase compiled lifecycle.** Discovery, configuration merging, dependency graph validation, route-table generation, event listener mapping and template compilation execute at build, deploy, install, update or extension-activation time via `ArtifactCompiler`, writing atomic PHP artifacts to `storage/compiled/`. Request execution performs zero reflection and zero directory scanning.

**D3 — Pre-boot L1 page cache fast path.** `public/index.php` checks L1 public page cache for anonymous `GET`/`HEAD` requests before container boot, emitting cached bytes with security headers and `ETag`/`304` handling. Authenticated or personalized traffic never enters shared caches.

**D4 — Explicit compiled middleware pipeline.** Each route group (`web`, `public-artifact`, `api`, `mcp`, `admin`, `installer`) runs a deterministic, compiled middleware stack with fixed security ordering: correlation/timing → error handling & redaction → security headers → request limits → path normalization → locale allow-list → static routing → authentication → rate limiting → CSRF → cache control → controller dispatch. Authentication runs before rate limiting so limits can key on the token or account as well as the IP.

**D5 — Multi-surface application spine.** Web HTML, `.md` Markdown, feeds, sitemaps, REST `/api/v1`, MCP and CLI are thin adapters over shared Application Services. Authorization always runs at the object level inside the application layer; API/MCP token scopes only constrain permissions and never grant access on their own (`SEC-B-02`).

**D6 — CQRS-lite read/write separation.** Write commands execute through repositories inside explicit `PDO` transactions (`ATTR_EMULATE_PREPARES => false`), enforcing domain invariants and emitting `ResourceChange` events to `InvalidationBus`. Read paths consume cached Read-Model Projections shared across HTML, Markdown, JSON-LD, feeds and sitemaps (`PERF-004`).

**D7 — Security primitives as core framework boundaries.** Contextual output escaping (`html`, `attr`, `url`, `jsonLd` + typed `SafeHtml`), centralized logger secret redaction (`SecretRedactor`), and a single SSRF-safe `OutboundHttpClient` (DNS resolution check, private/metadata IP block, redirect re-validation, size/time bounds) are core framework contracts, not per-module conventions.

**D8 — Shared declarative module model.** Core modules (`app/Modules/*`) and third-party extensions (`extensions/*`) register routes, services, listeners, migrations, templates and slots through the same declarative `ModuleInterface`/manifest compiled into `storage/compiled/`. A `config/safe_mode.lock` recovery flag boots core-only compiled artifacts if an extension faults.

**D9 — Bounded opportunistic job execution.** Background work (sitemaps, feeds, IndexNow, cleanup, updates) queues in a database-backed `jobs` table and runs via optional cron or a strictly time-boxed, single-flight opportunistic runner on hosts without cron.

**D10 — PSR interoperability baseline.** Adopt PSR-4 (autoloading), PSR-3 (logging), PSR-11 (container), PSR-14 (events), PSR-16 (cache base extended with tags/locks) and PSR-20 (clock) as **interfaces only**. HTTP messages are lean PHP 8.5 `readonly` types in `app/Contracts/Http` with an optional PSR-7 bridge (resolved decision 1). No PSR implementation package is a runtime dependency (resolved decision 5).

**D11 — Single content (thread) module.** `Questions`, `Answers`, `Clarifications` and `Comments` are sub-namespaces of one `app/Modules/Content` module, not four modules that may not import each other (resolved decision 6). The four share one node table, one thread invariant and transactions that span them, so a module boundary between them would be fiction enforced by ceremony.

## Alternatives

- **Adopting a full-stack third-party framework (Laravel, Symfony full-stack).** Faster initial scaffolding, but violates the charter's lightweight own-framework requirement, pulls large dependency trees onto shared hosting, and couples extension contracts to an external vendor's release cycle. Rejected (aligned with ADR 0003).
- **Flat MVC structure without module boundaries.** Simpler initially, but invites circular dependencies across Q&A, users, SEO, localization, API and MCP, making parallel workstreams and future extraction/maintenance fragile. Rejected in favour of D1.
- **Runtime service discovery and dynamic reflection container.** Avoids a compile step, but violates shared-hosting CPU budgets (`≤ 20 ms` uncached) and pushes wiring errors from deploy time into production requests. Rejected in favour of D2.
- **Separate codebases or controllers with duplicated auth/query logic for REST and MCP.** Fast to prototype, but creates authorization drift and public-artifact leakage risks (`SEC-B-01`, `SEC-D-04`). Rejected in favour of D5.
- **Mandatory Redis or daemon worker for queues and caching.** Simplifies async work, but disqualifies ordinary shared hosting. Rejected in favour of atomic file cache + D9.

## Security and performance implications

- **Boundary enforcement reduces blast radius:** Isolating `app/Core` from `app/Modules` and requiring `Authorizer`, `OutboundHttpClient`, `Escaper` and `SecretRedactor` at the contract layer makes secure paths the default and auditable in one place.
- **Visibility-safe invalidation:** Any transition from public to private/moderated/deleted must invalidate L1/L2/L3 caches synchronously without stale-while-revalidate (`SEC-D-04`).
- **Compiler as a privileged surface:** `ArtifactCompiler` writes executable PHP into `storage/compiled/`; compilation must only run from trusted build, CLI, installer, updater or administrator-approved extension lifecycle paths — never from unauthenticated requests (`B7`, `B9`).
- **Performance predictability:** Pre-boot L1 hits return before container creation; uncached misses use OPcache-backed compiled arrays and projections with per-route query budgets asserted in CI.

## Shared hosting implications

- Release ZIPs ship pre-built `storage/compiled/` artifacts and a classmap-authoritative autoloader, requiring zero Composer or CLI access on the target host.
- `storage/compiled/` and `storage/cache/` stay outside `public/` with restrictive permissions (`0750`/`0640`).
- Each build goes to a new `storage/compiled/<build-id>/` directory published by an atomic `rename()` of one pointer file, so partial writes are never visible and OPcache never needs a reset, which shared hosts often forbid (`opcache.restrict_api`).
- Cron is optional; opportunistic job execution keeps periodic tasks bounded within standard PHP `max_execution_time` limits.

## Compatibility and migration

- No runtime code exists yet; adopting this blueprint before `CORE-001` avoids retrofitting module boundaries, compiled containers and multi-surface services later.
- Existing drafted contracts (`app/Contracts/Localization/*`, `app/Contracts/Seo/*`) already follow D1 (primitives and allow-listed tags only, zero `app/Core` dependencies) and remain unchanged.
- Versioning of `app/Contracts` begins at v1.0; breaking changes before v1.0 require an ADR update and affected workstream sign-off.

## Consequences

Positive: clear ownership for parallel `v0.1`–`v0.6` workstreams, enforceable framework/CMS separation, one authorization and projection spine across Web/REST/MCP, shared-hosting viability without sacrificing sub-20ms uncached budgets, and safe-mode recovery for extensions. Negative: upfront investment in `ArtifactCompiler` and architecture boundary tests, and stricter discipline when modules need cross-cutting data. Neutral: dev mode needs an ergonomic auto-recompile trigger so the compile step does not slow contributors down.

## Public contract decisions (`GOV-011`)

Every type in `app/Contracts/` is reviewed here: 46 interfaces and 15 immutable value types across 17 packages. **All 61 are kept.** None is removed and none changes signature at this approval; the reasons below are the record of that decision, and the failure column is the normative statement of how each method fails. Where an existing docblock is silent, this table is the source of truth and the docblock must be brought into line when the implementing task touches the file.

Three rules follow from approving these contracts:

1. **A contract change after approval requires an ADR update.** Adding, removing or re-signing a method in `app/Contracts/` is an architecture change, not a refactor: it needs an update to this ADR, sign-off from the affected workstream owners, and a version note. `app/Contracts/` is semver public API from v1.0.
2. **Failure is part of the signature.** A method that can fail must say how: a nullable return, a boolean, or a named exception. "Throws something" is not a contract.
3. **Implementations may not soften a failure.** An implementation that returns a default where this table says "throws", or throws where it says "returns false", is a defect even if every happy-path test passes.

| Package | Interface | Needed by | Failure behaviour |
| --- | --- | --- | --- |
| `Auth` | `Authorizer` | SEC-001–004, QA-001, API, MCP | `allows` returns `false` for an unknown ability or resource type and never throws; `authorize` returns void and throws `AuthorizationDenied` on denial, carrying no resource detail. |
| `Auth` | `Policy` | SEC-003 | `resourceType` is pure; `evaluate` returns `false` for an unknown actor or object rather than throwing, so a policy cannot fail open by exception. |
| `Auth` | `SessionStore` | SEC-002 | `read` returns `null` for an absent or expired session; `write`, `regenerate`, `destroy` and `revokeForUser` return void and are no-ops for a session that is gone; a storage failure throws rather than silently dropping a session. |
| `Cache` | `CacheStore` | CACHE-001 | `get` returns the default on a miss; `set` and `delete` return `false` on a driver failure instead of throwing; `has` returns `false` on a miss. |
| `Cache` | `InvalidationBus` | CACHE-005 | `publish` returns void; one subscriber failing is logged and does not abort the remaining subscribers. |
| `Cache` | `StampedeLock` | CACHE-004 | `acquire` returns `null` when the lock is held, not an exception; `release` returns void and ignores a token that no longer owns the lock. |
| `Cache` | `TaggedCache` | CACHE-005 | `setWithTags` returns `false` when the write fails; `invalidateTags` returns void and is idempotent for unknown tags. |
| `Config` | `ConfigRepository` | CORE-002 | `has` and `get` return `false`/the default for a missing key; `string`, `int` and `bool` throw `MissingConfig` for a missing key and `InvalidConfigType` for a wrong type, never coercing silently. |
| `Container` | `Container` | CORE-004 | `get` throws `\RuntimeException` when the service is unknown or cannot be constructed, and lets a constructor exception propagate unchanged; `has` returns `false` for unknown identifiers. |
| `Container` | `ContainerBuilder` | CORE-004 | `register` throws `\InvalidArgumentException` for a duplicate incompatible definition; `alias` returns void and adds no failure of its own; `definitions` returns the compiled map. |
| `Content` | `ContentService` | QA-001, PERF-004 | `findProjection` returns `null` when the actor may not see the resource, so visibility failures are indistinguishable from absence; `findPublicBySlug` returns `null` for a draft or unknown slug; neither throws for a visibility decision. |
| `Database` | `Connection` | DB-001–DB-005 | `fetchAll` and `fetchOne` throw `QueryFailed` carrying the driver code on a SQL error, and `fetchOne` returns `null` for an empty result; `execute` returns the affected count, where `0` is success; `lastInsertId` throws when the driver has no id. |
| `Database` | `Migration` | DB-002, UPD-005 | `up` and `down` throw `MigrationFailed` and leave the version unrecorded; `isReversible` returns `false` rather than throwing; `version` and `description` are pure. |
| `Database` | `QueryProfiler` | DB-005, PERF-007 | `record` is a no-op when profiling is disabled; `queryCount` and `totalDurationMs` return `0`, `entries` returns an empty array, and `reset` returns void; nothing throws, so profiling can never break a request. |
| `Database` | `TransactionManager` | DB-001 | `run` rethrows the callback exception after rollback; a commit failure throws `TransactionFailed`; `nestingLevel` returns `0` outside a transaction. |
| `Events` | `DomainEvent` | QA, EXT | `eventName` and `occurredAt` are pure and never throw; `occurredAt` is an ISO 8601 UTC string. |
| `Events` | `EventDispatcher` | CORE-010 | `dispatch` returns the same event object and does not throw for a listener exception, which is logged; listeners run in declared priority order. |
| `Extension` | `ArtifactContributor` | EXT-001–007, PERF-008 | `routes`, `eventListeners`, `templateNamespaces` and `templateSlots` return arrays, empty when nothing is contributed, and never throw, so a broken contributor cannot block compilation. |
| `Extension` | `ModuleInterface` | CORE-011 | `id` is pure; `registerServices` throws `DuplicateService` on a collision; `migrations` returns an empty list when there are none. |
| `Http` | `Middleware` | CORE-006 | `process` returns a `Response` and must pass the next response through unchanged when it does not handle the request; a throwable propagates to the error middleware. |
| `Http` | `OutboundHttpClient` | SEC-012 | `send` throws `OutboundBlocked` for a forbidden scheme, a resolved private/metadata address, or a redirect to one, and `OutboundTimeout`/`OutboundTooLarge` at the bounds; it never returns a body for a blocked request. |
| `Http` | `Router` | CORE-005 | `match` returns `null` when no route matches; `allowedMethods` returns an empty array for an unknown path; a malformed compiled table throws at build time, never per request. |
| `Http` | `UrlGenerator` | CORE-005 | `path` and `absolute` throw `UnknownRoute` for an unregistered name and `MissingParameter` for a required parameter; they never emit a URL with a placeholder left in. |
| `Jobs` | `JobDispatcher` | CORE-013, MAIL-001 | `dispatch` returns the job id and throws `QueueFailed` when the row cannot be written; it never silently drops a job. |
| `Jobs` | `JobHandler` | CORE-013 | `supports` is pure; `handle` throws and the runner records the failure against the attempt count instead of swallowing it. |
| `Localization` | `CatalogueLoader` | I18N-003 | `load` throws `InvalidArgumentException` for a locale outside the allow-list or an unknown domain, which makes the allow-list a control rather than a convention; `domains` returns the available domains; `version` changes whenever the effective catalogue changes, including after a site override is written. |
| `Localization` | `LocaleResolver` | I18N-002 | `resolve` throws `InvalidArgumentException` when `$available` is empty or `$default` is absent from it, and otherwise always returns an installed locale without propagating malformed `Accept-Language`; `fallbackChain` returns a non-empty chain ending at the default. |
| `Localization` | `Translator` | I18N-002, I18N-003 | `translate` throws `InvalidArgumentException` for an unknown message ID or a parameter that does not satisfy its pattern; `has` returns `false` for an unknown ID; `withLocale` returns a translator bound to a validated locale and rejects a tag outside the allow-list. |
| `Logging` | `Logger` | LOG-001–LOG-005 | `log`, `info`, `warning`, `error` and `critical` return void and never throw into the caller; a write failure is dropped rather than converted into an application error. |
| `Logging` | `Redactor` | LOG-002 | `registerSecret`, `redactContext` and `redactString` are pure and never throw; a value it cannot inspect is replaced wholesale rather than passed through. |
| `Mail` | `Mailer` | MAIL-001–MAIL-004 | `queue` returns the job id and throws `MailRejected` for an invalid message; `sendNow` returns the transport id and throws `TransportFailed` on a permanent failure, and never reports success for something merely queued. |
| `Mail` | `MailTransport` | MAIL-002 | `name` is pure; `send` throws `TransportFailed` with a redacted reason and never throws a message containing credentials. |
| `Rendering` | `Escaper` | CORE-008 | `html`, `attr`, `url` and `jsonLd` return escaped output and never throw; `jsonLd` returns JSON that cannot be terminated by its input. |
| `Rendering` | `TemplateEngine` | CORE-008, UI | `render` throws `TemplateNotFound` for an unknown template and lets a template exception propagate; `renderSlot` returns `SafeHtml`, and an empty slot renders empty rather than erroring. |
| `Security` | `AuditLogger` | SEC-009 | `record` returns void and never throws; a failed audit write surfaces in health rather than blocking the action. |
| `Security` | `CsrfTokenManager` | SEC-004 | `token` returns a string and throws when the session has no id; `verify` returns `false` for a missing, malformed or cross-purpose token and never throws; `rotate` returns void. |
| `Security` | `PasskeyVerifier` | SEC-011 | `createChallenge` returns a single-use challenge; `verifyRegistration` and `verifyAssertion` throw `PasskeyRejected` for a wrong origin, wrong RP ID, replayed challenge, missing `UV` or regressed `sign_count`, and never return `true` on a parse error. |
| `Security` | `PasswordHasher` | SEC-001 | `hash` throws on an unsupported algorithm; `verify` returns `false` for a malformed stored hash instead of throwing; `needsRehash` returns `false` for an unreadable hash. |
| `Security` | `RateLimiter` | SEC-005 | `hit` returns the counters (allowed, remaining, reset) and never throws; when the store is unavailable it fails closed (denied) rather than open; `reset` returns void. |
| `Security` | `SecretBox` | SEC-010, ADR 0005 D7 | `encrypt` returns an envelope; `decrypt` throws `DecryptionFailed` for tampered ciphertext, a wrong AAD or an unknown key id, and never returns partial plaintext; `needsReencrypt` returns `false` for an unparseable envelope. |
| `Security` | `TotpVerifier` | SEC-007 | `generateSecret` returns a 160-bit seed; `provisioningUri` throws for an empty issuer; `verify` returns `false` for a wrong, replayed or out-of-window code and never throws. |
| `Seo` | `MarkdownRepresentation` | SEO-007 | `render` throws `InvalidArgumentException` for an unknown type, a resource that is not publicly visible, or a locale the site does not serve, so a draft is refused rather than redacted; output is deterministic per content revision so it can be cached by `ETag`. |
| `Seo` | `SitemapSource` | SEO-005 | `name` is pure; `entries` yields an empty iterable for a locale with no public content and never throws for a cursor past the end; `lastModified` returns `null` when nothing is published. |
| `Seo` | `StructuredData` | SEO-003 | `graph` throws `InvalidArgumentException` for an unknown type or a resource that is not publicly visible, and returns a JSON-serializable array without serializing it, because the framework owns the encoding boundary that prevents a JSON-LD breakout. |
| `Validation` | `Rule` | CORE-007 | `validate` returns the first error message, or `null` when the value passes; it never throws for bad input. |
| `Validation` | `Validator` | CORE-007 | `validate` returns a `ValidationResult` carrying errors and never throws for invalid input; malformed rule definitions throw `InvalidRule`, which is a programming error, not user input. |

**The 15 value types** — `Auth\Actor`, `Cache\ResourceChange`, `Container\ServiceDefinition`, `Content\ContentBlock`, `Content\DocumentModel`, `Content\ReadProjection`, `Content\Visibility`, `Extension\ExtensionManifest`, `Http\Request`, `Http\Response`, `Http\RouteMatch`, `Jobs\Job`, `Mail\EmailMessage`, `Rendering\SafeHtml`, `Validation\ValidationResult` — are all **kept** as immutable, validated objects. Each is constructed through its own factory or constructor and throws `InvalidValue` for out-of-range, unsafe or self-inconsistent input; none can exist in a partially valid state, and none exposes a setter. `Rendering\SafeHtml` in particular can only be produced by the escaper or an audited renderer, which is what makes raw HTML a typed decision rather than a convention.

### Known gap recorded at approval

17 interfaces currently carry no failure vocabulary in their docblocks (`Auth\Policy`, `Cache\InvalidationBus`, `Cache\TaggedCache`, `Database\QueryProfiler`, `Events\DomainEvent`, `Events\EventDispatcher`, `Extension\ArtifactContributor`, `Extension\ModuleInterface`, `Http\Middleware`, `Jobs\JobDispatcher`, `Logging\Logger`, `Logging\Redactor`, `Rendering\Escaper`, `Security\CsrfTokenManager`, `Security\PasswordHasher`, `Security\RateLimiter`, `Validation\Validator`). Their behaviour is fixed by the table above, so the contract is not ambiguous; bringing the docblocks into line needs a change under `app/Contracts/`, which this task's allowed paths exclude. It is recorded here as a follow-up owned by `TEST-001`'s contract tests, which must assert these failure modes rather than only the happy path.

## Resolved decisions

Each open decision is answered below with the constraint that settled it. `GOV-004` records these; `GOV-011` inherits them for the public contracts.

1. **HTTP messages — lean PHP 8.5 `readonly` `Request`/`Response` in `app/Contracts/Http`, with an optional PSR-7 bridge.** The hot path must not allocate mutable stream objects or run reflection, and D2 already compiles wiring ahead of time. A PSR-7 bridge is available for extensions that already speak PSR-7, so interoperability is preserved without paying its cost on every request; the bridge is the seam that keeps this decision reversible.
2. **Template engine — restricted PHP template dialect with compile-time and static checks.** Templates compile to PHP that OPcache serves like any other artifact (D2), and output escaping is already explicit through `Escaper` and typed `SafeHtml` (D7). A bespoke auto-escaping template compiler would add a new parser and a new security surface to audit; the restricted dialect plus static rules that reject unescaped output outside the approved sinks reaches the same guarantee with less novel code.
3. **Document blocks — validated JSON block schema plus a plain-text search column.** Blocks are the single authoritative representation; HTML, Markdown, JSON-LD, feeds, sitemaps and `llms.txt` are renderings of the same blocks (see [SEO](../SEO.md)). Markdown stays an *output* representation, not an input format, so no CommonMark parser sits on the write path and no second source of truth can drift. This follows from decision 5.
4. **Development compilation — always execute compiled artifacts, with automatic recompilation in development.** Development and production then run the same container, route table, event map and templates, which removes the "works in development, breaks compiled" class of defect the charter's evidence rule exists to prevent. The cost is one ergonomic trigger: a file watcher or request-time staleness check in development only.
5. **Runtime dependency floor — PHP 8.5 built-ins and PSR interface packages only.** Approved PSR interfaces (PSR-4, PSR-3, PSR-11, PSR-14, PSR-16, PSR-20) are contracts, not implementations. SQL, HTTP, templates, crypto and mail are written against `app/Contracts` or PHP built-ins (`PDO`, `sodium`, `password_hash`, `intl`, `XMLWriter`). This keeps the release ZIP small, keeps the audited surface small, and leaves the target host free of Composer. Any additional library requires an ADR amendment naming the library and its security review.
6. **Content granularity — one content (thread) module with `Questions`, `Answers`, `Clarifications` and `Comments` as sub-namespaces** (D11). The four share one node table, one thread invariant (parent types, `root_id`, depth) and transactions that span them; splitting them into modules that may not import each other would force those invariants through `app/Contracts` or duplicate them. This follows the 2026-12-02 review recommendation.

## Approval

Accepted for `GOV-004` (architecture and module boundaries) on 2026-12-06 by the independent maintainer, recorded in the pull request that merged this ADR; `GOV-011` inherits the six resolved decisions for the public contracts. D1, D2 and D5 remain the most expensive decisions to reverse and are the primary review focus, alongside decisions 1 and 5, which this comparison table makes jointly load-bearing.
