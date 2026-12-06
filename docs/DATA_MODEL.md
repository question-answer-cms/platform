# Data model and migration contract

The storage contract for the Q&A core: what a content node is, which supporting tables exist, how they are indexed, and the rules every migration follows on both MySQL 8.4 LTS and MariaDB 10.11 LTS. It is adopted by `GOV-009`; the architectural context is [ARCHITECTURE](ARCHITECTURE.md) and [ADR 0004](adr/0004-framework-architecture.md), and the security obligations are `SEC-C-01`, `SEC-D-02`, `SEC-D-03`, `SEC-D-05`, `SEC-A-02` and `SEC-G-06` in [security requirements](SECURITY_REQUIREMENTS.md).

This page defines the core schema only. Votes, tags, collections, reports, search indexing, translations, extensions and SEO artifacts each get their own detail from their own tasks; where a table is named here, it is because a task in `v0.1` or `v0.2` needs it to exist.

## Content nodes

One table holds every piece of authored content, with the type deciding what the specialised columns mean. This is ADR 0004 decision 6 in storage form: questions, answers, clarifications and comments share one node table, one thread invariant and the transactions that span them.

`content_nodes`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `BIGINT UNSIGNED` | no | Primary key, generated in PHP, never by the engine |
| `type` | `VARCHAR(16)` | no | `question`, `answer`, `clarification`, `comment`; `CHECK` constraint, not `ENUM` |
| `parent_id` | `BIGINT UNSIGNED` | yes | `NULL` only for a `question`; `FOREIGN KEY` to `id`, `ON DELETE RESTRICT` |
| `root_id` | `BIGINT UNSIGNED` | no | The owning question's `id`, including for the question itself |
| `depth` | `TINYINT UNSIGNED` | no | `0` for a question, `parent.depth + 1` otherwise; `CHECK (depth <= 6)` |
| `author_id` | `BIGINT UNSIGNED` | no | `FOREIGN KEY` to `users.id`, `ON DELETE RESTRICT` |
| `status` | `VARCHAR(16)` | no | `draft`, `published`, `moderated`, `deleted` |
| `visibility` | `VARCHAR(16)` | no | `public`, `unlisted`, `private` |
| `locale` | `VARCHAR(35)` | no | BCP 47 tag, validated against the installed allow-list before it is written |
| `translation_group_id` | `BINARY(16)` | yes | Groups the same content across locales |
| `current_revision_id` | `BIGINT UNSIGNED` | yes | `FOREIGN KEY` to `content_revisions.id`; `NULL` only while a draft has no body |
| `body_text` | `MEDIUMTEXT` | no | Plain-text projection of the current revision, for search; never parsed back |
| `published_at` | `DATETIME(6)` | yes | UTC; set on the transition to `published` |
| `created_at` | `DATETIME(6)` | no | UTC |
| `updated_at` | `DATETIME(6)` | no | UTC; changes on any visible node change under the root |
| `deleted_at` | `DATETIME(6)` | yes | Soft delete; privacy deletion is `SEC-008` |

**The thread invariant.** `root_id` always names a row whose `type` is `question`, `depth` equals the parent's plus one, and a row may never be its own ancestor. The application enforces type/parent rules inside the same transaction that inserts the node; a `CHECK` cannot express "parent must be an answer" without a trigger, so it is a tested invariant (`QA-001`), not a schema constraint.

**Maximum depth** is a stored configuration value, six by default, and it is enforced both in the application and by the `CHECK` on `depth`. A stored bound is what keeps thread rendering, JSON-LD nesting and Markdown generation bounded for every consumer.

**Blocks, not HTML.** The body of a revision is a validated JSON block document (`content_revisions.body_blocks`). `content_nodes.body_text` is a derived plain-text column for search and must never become a second source of truth. No query filters on JSON internals — see the portability rules below.

`content_revisions`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `BIGINT UNSIGNED` | no | Primary key |
| `node_id` | `BIGINT UNSIGNED` | no | `FOREIGN KEY` to `content_nodes.id`, `ON DELETE CASCADE` |
| `body_blocks` | `JSON` | no | Validated block document |
| `editor_id` | `BIGINT UNSIGNED` | no | `FOREIGN KEY` to `users.id` |
| `created_at` | `DATETIME(6)` | no | UTC; the revision history `SEC-D-03` requires |

## Accounts, sessions and tokens

`users`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `BIGINT UNSIGNED` | no | Primary key |
| `email` | `VARCHAR(254)` | no | Stored lower-cased and normalised; `UNIQUE` |
| `display_name` | `VARCHAR(100)` | no | Human ordering uses ICU in PHP, not the column collation |
| `password_hash` | `VARCHAR(255)` | yes | `password_hash()` output; `NULL` for a passkey-only account |
| `status` | `VARCHAR(16)` | no | `active`, `disabled`, `pending` |
| `locale` | `VARCHAR(35)` | no | The recipient locale for mail |
| `mfa_required` | `TINYINT(1)` | no | Role policy snapshot at last sign-in |
| `created_at` / `updated_at` | `DATETIME(6)` | no | UTC |

Roles and permissions are stored as three tables: `roles` (`id`, `key`, `name`), `permissions` (`id`, `key`), and the links `role_user` (`user_id`, `role_id`, primary key on both) and `role_permission` (`role_id`, `permission_id`). A permission key is the string an `Authorizer` policy checks; object-level checks still run in the application and are never inferred from a role (`SEC-B-01`, `SEC-B-02`).

`sessions`

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `VARBINARY(32)` | no | Primary key; the raw session id is never stored |
| `user_id` | `BIGINT UNSIGNED` | no | `FOREIGN KEY`, `ON DELETE CASCADE` |
| `state` | `VARCHAR(16)` | no | `pending_mfa` or `authenticated` (`SEC-A-02`) |
| `device_summary` | `VARCHAR(255)` | yes | For "sign out other devices" (ADR 0005 D8) |
| `created_at` | `DATETIME(6)` | no | UTC |
| `last_seen_at` | `DATETIME(6)` | no | Idle timeout |
| `absolute_expires_at` | `DATETIME(6)` | no | Absolute timeout |

`tokens` covers every single-use, hashed, expiring bearer: email verification, password reset, email change, MFA recovery and MCP access tokens (`SEC-A-08`, `SEC-E-04`).

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `BIGINT UNSIGNED` | no | Primary key |
| `token_hash` | `BINARY(32)` | no | SHA-256 of the raw token; `UNIQUE` |
| `purpose` | `VARCHAR(24)` | no | `verify_email`, `reset_password`, `change_email`, `recovery`, `mcp_access` |
| `user_id` | `BIGINT UNSIGNED` | yes | `NULL` only for a token not yet bound to an account |
| `secret_ref` | `BINARY(16)` | yes | `SecretBox` key id when the payload is encrypted (`SEC-D-05`) |
| `expires_at` | `DATETIME(6)` | no | UTC |
| `used_at` | `DATETIME(6)` | yes | Set once, atomically, on consumption |

Long-lived secrets that must be read back — TOTP seeds, SMTP passwords, DKIM keys, AI provider keys — are stored as `SecretBox` ciphertext with a key id, never as plaintext (`SEC-D-05`).

## Jobs, audit and settings

`jobs` backs `CORE-013`, the mail queue (`MAIL-001`) and artifact regeneration. It is the one table whose access pattern is a contended dequeue, so its index is part of the contract.

| Column | Type | Null | Notes |
| --- | --- | --- | --- |
| `id` | `BIGINT UNSIGNED` | no | Primary key |
| `queue` | `VARCHAR(32)` | no | `mail`, `artifacts`, `cleanup` |
| `priority` | `TINYINT UNSIGNED` | no | Lower is sooner; `high` priority mail is `0` |
| `payload` | `JSON` | no | Never a serialised object |
| `dedupe_key` | `VARBINARY(32)` | yes | `UNIQUE` per queue, so a re-queued publish does not double-write |
| `available_at` | `DATETIME(6)` | no | UTC; backoff pushes this forward |
| `reserved_at` | `DATETIME(6)` | yes | Single-flight claim |
| `attempts` | `SMALLINT UNSIGNED` | no | Bounded retries |
| `failed_at` / `last_error` | `DATETIME(6)` / `VARCHAR(500)` | yes | Redacted before it is written |

`audit_events` is append-only: `id`, `occurred_at` (UTC), `actor_id` (nullable for anonymous), `action` (`VARCHAR(64)`), `target_type`, `target_id`, `request_id`, `ip_hash`, `details` (`JSON`, redacted). No update or delete path exists for this table, and retention is bounded by the log rotation policy (`LOG-003`).

`settings` is a simple key/value store: `key` (`VARCHAR(128)`, primary key), `value` (`JSON`), `updated_at`, `updated_by`. Compiled settings are baked into `storage/compiled/config.php` at deploy; runtime reads go through `ImmutableConfig`, not through this table.

`schema_migrations` is the journal `SEC-G-06` and `UPD-005` require: `version` (`VARCHAR(20)`, primary key), `description`, `applied_at` (UTC), `checksum` (`BINARY(32)`). A checksum mismatch is an error, not a warning, because it means a released migration was edited.

## Index plan

Every index below exists for a named query shape; an index with no reader is a cost without a reason.

| Table | Index | Serves |
| --- | --- | --- |
| `content_nodes` | `PRIMARY KEY (id)` | Identity |
| `content_nodes` | `UNIQUE (root_id, depth, id)` | One-query thread load ordered by depth (`FRAMEWORK_PERFORMANCE` §5) |
| `content_nodes` | `INDEX (parent_id)` | Direct replies |
| `content_nodes` | `INDEX (status, visibility, published_at)` | Public feeds and the page cache pre-check |
| `content_nodes` | `INDEX (type, status, published_at)` | Question list |
| `content_nodes` | `INDEX (author_id)` | Profile and moderation views |
| `content_nodes` | `INDEX (translation_group_id)` | Translation grouping (`I18N-004`) |
| `content_revisions` | `INDEX (node_id, created_at)` | Revision history |
| `users` | `UNIQUE (email)` | Sign-in and enumeration-safe lookup |
| `sessions` | `INDEX (user_id)` | Sign out all devices |
| `sessions` | `INDEX (absolute_expires_at)` | Expiry sweep |
| `tokens` | `UNIQUE (token_hash)` | Single-use lookup |
| `tokens` | `INDEX (user_id, purpose)` | Invalidate prior tokens on reissue |
| `jobs` | `INDEX (queue, priority, available_at)` | Contended dequeue |
| `jobs` | `UNIQUE (queue, dedupe_key)` | Re-queue suppression |
| `audit_events` | `INDEX (occurred_at)` | Retention sweep |
| `audit_events` | `INDEX (target_type, target_id, occurred_at)` | Per-object history |

Full-text search is deliberately **not** committed here: `SEARCH-001` chooses between an engine `FULLTEXT` index on `body_text` and a derived index, and this document does not pre-empt it. What is committed is that `body_text` exists and is derived, never hand-written.

## Migration contract

Migrations live in `database/migrations/`, one class per file, each implementing `Migration` ([`app/Contracts/Database/Migration.php`](../app/Contracts/Database/Migration.php)).

**Naming.** `NNNN_snake_case_description.php` with a four-digit zero-padded version, for example `0001_create_content_nodes.php`. `version()` returns the same four digits as a string. Versions are ordered lexically and never reused; a deleted migration frees no number.

**One change per migration.** A migration creates or alters one logical unit and does not mix schema with bulk data. Where a change needs a backfill, the migration provides the schema and a resumable, separately versioned step performs the data work, so an interrupted run can continue instead of restarting.

**Reversibility.** Every migration implements `down()`, and `isReversible()` returns `true` unless the change genuinely cannot be undone. An irreversible migration returns `false` and documents its recovery procedure in the class docblock and in the release notes; `SEC-G-06` forbids an unnamed irreversible step.

**Never edit a released migration.** Its checksum is recorded in `schema_migrations`; a mismatch fails the run. Corrections are a new migration.

**Journal and resumability.** Both engines commit DDL implicitly, so a migration is not atomic. The runner records a version only after its statements complete, and the updater's journal (`UPD-005`) makes a partially applied run visible and resumable rather than silently re-runnable.

**Strict mode.** Connections set `SQL_MODE` to a strict profile: no silent truncation, no zero dates, `ONLY_FULL_GROUP_BY`. Weaker mode is not a supported configuration.

### SQL subset shared by MySQL 8.4 and MariaDB 10.11

Both engines are supported, so a migration uses the intersection unless an abstraction in `app/Core/Database/` hides the difference.

**Allowed:** `InnoDB`, `BIGINT UNSIGNED`, `VARCHAR`, `TEXT`/`MEDIUMTEXT`, `JSON` as a storage type, `DATETIME(6)`, `TINYINT(1)` for booleans, `CHECK` constraints, `FOREIGN KEY` with `RESTRICT`/`CASCADE`, composite and unique indexes, `ON UPDATE CURRENT_TIMESTAMP`, transactional DML, keyset pagination with `(a, b) > (?, ?)`.

**Forbidden unless abstracted:** queries that traverse JSON with `->`/`JSON_EXTRACT`; `utf8mb4_0900_*` collations (MariaDB has no equivalent); engine-specific `ALTER TABLE ... ALGORITHM=`/`LOCK=` clauses; generated columns; window functions in core queries; `INSERT ... ON DUPLICATE KEY UPDATE` with engine-specific alias syntax; `ENUM` (use `VARCHAR` + `CHECK`); sequence objects; partial and invisible indexes; `GET_LOCK` in web requests.

**Identifiers versus human text.** Columns compared for identity — `email`, `locale`, `key`, slugs — use `utf8mb4_bin`, so equality behaves the same on both engines. Columns holding human text use the engine default collation but are never relied on for correctness; ordering and case-folding for display happen in PHP with ICU, which is also what makes sorting identical across engines.

**Identifiers are generated in PHP**, not by the engine: a UUIDv7-style `BINARY(16)` or a `BIGINT` allocated by the application. Auto-increment is used only where a monotonic key is harmless (`content_nodes.id`, `audit_events.id`), because `lastInsertId()` behaviour across the two engines is one difference not worth depending on.

## How the Database contracts match this document

| Contract | Role in this schema |
| --- | --- |
| `Connection` | The only way a query runs: `fetchAll`, `fetchOne`, `execute`, `lastInsertId`, always with bound parameters (`SEC-C-01`) and native prepares. No ORM and no query builder on the read path. |
| `TransactionManager` | The boundary for the invariants above: node insert plus thread update, accepted answer plus counters, vote plus score. Nested calls use savepoints. |
| `Migration` | `version()`, `description()`, `isReversible()`, `up()`, `down()` — the contract the migration rules above are written against. |
| `QueryProfiler` | Decorates `Connection` to enforce the per-route query budgets (`DB-005`, `PERF-007`); the index plan is what makes those budgets reachable. |

No interface in `app/Contracts/Database/` needs to change for this document, and none was changed: the schema was designed against them. If a later task needs a new method, it goes through an ADR update as ADR 0004 requires.
