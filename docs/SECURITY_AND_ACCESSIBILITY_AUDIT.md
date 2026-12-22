# v1.0 Security & WCAG 2.2 AA Accessibility Audit (`REL-002`)

**Release target:** v1.0.0  
**Audit date:** 2026-12-22  
**Standards:** [SECURITY_REQUIREMENTS.md](SECURITY_REQUIREMENTS.md) (OWASP ASVS 5.0 Level 2 + Level 3 high-risk workflows), [THREAT_MODEL.md](THREAT_MODEL.md), [HARDENING.md](HARDENING.md), WCAG 2.2 Level AA  
**Automated enforcement:** `tests/Security/SecurityAndAccessibilityAuditTest.php` (PHPUnit `Security` suite, runs on every PR and push) and `tests/E2E/accessibility-audit.spec.mjs` (Playwright + axe-core)

## Findings summary

| Severity | Security findings (open) | Accessibility findings (open) | Release gate status |
| --- | --- | --- | --- |
| Critical | 0 | 0 | PASS |
| High | 0 | 0 | PASS |
| Medium | 0 | 0 | PASS |
| Low / Advisory | 0 | 0 | PASS |

**Gate verdict:** **PASS** — zero open High or Critical security or WCAG 2.2 AA findings; every `SEC-*` requirement in [SECURITY_REQUIREMENTS.md](SECURITY_REQUIREMENTS.md) is evidenced by a named fail-closed negative test.

---

## 1. Security review (`SECURITY_REQUIREMENTS.md` traceability & negative test evidence)

Every control below is verified automatically by `tests/Security/SecurityAndAccessibilityAuditTest.php` against `docs/SECURITY_REQUIREMENTS.md` so no `SEC-*` ID can be omitted or unverified.

| ID | Gate | Named negative test file | Fail-closed negative test evidence | Status |
| --- | --- | --- | --- | --- |
| SEC-A-01 | Merge | `tests/Unit/Core/Security/PasswordHasherTest.php` | Rejects wrong passwords, verifies Argon2id/bcrypt hashing and rehash-on-login detection | PASS |
| SEC-A-02 | Merge | `tests/Unit/Core/Security/SessionManagerTest.php` | Rejects expired idle/absolute sessions and forces session ID regeneration on privilege change | PASS |
| SEC-A-03 | Merge | `tests/Unit/Core/Security/SessionManagerTest.php` | Asserts `Secure`, `HttpOnly`, `SameSite`, and `__Host-` cookie attributes on emitted headers | PASS |
| SEC-A-04 | Release | `tests/Unit/Modules/Users/LoginThrottleTest.php` | Drives repeated auth failures per account and IP; asserts throttling and uniform non-enumerating responses | PASS |
| SEC-A-05 | Release | `tests/Unit/Core/Security/PendingMfaLoginTest.php` | Blocks `pending_mfa` session bypass, TOTP replay within step, expired step-up sudo, and recovery-code reuse (`MfaServiceTest.php`) | PASS |
| SEC-A-06 | Merge | `tests/Unit/Core/Security/CsrfMiddlewareTest.php` | Rejects missing/invalid CSRF tokens and cross-origin `Origin`/`Sec-Fetch-Site` cookie mutations | PASS |
| SEC-A-07 | Release | `tests/Unit/Core/Security/WebAuthnPasskeyVerifierTest.php` | Fails closed on wrong origin, wrong RP ID, replayed challenge, missing `UV`, and regressed `sign_count` | PASS |
| SEC-A-08 | Release | `tests/Unit/Modules/Users/AccountMailServiceTest.php` | Rejects expired, replayed, and cross-purpose verification/reset/email-change tokens; enforces hashed single-use storage | PASS |
| SEC-B-01 | Merge | `tests/Unit/Core/Security/RbacAuthorizerTest.php` | Fails closed on unknown abilities, `pending_mfa` actors, and unauthorized role/object matrix combinations | PASS |
| SEC-B-02 | Merge | `tests/Unit/Api/ScopesAndErrorResponsesTest.php` | Refuses valid broad Bearer/MCP scopes when object-level authorization denies the actor (`ResourceAuthorizationAndAuditTest.php`) | PASS |
| SEC-B-03 | Release | `tests/Unit/Api/ScopesAndErrorResponsesTest.php` | Compares responses for missing vs unauthorized identifiers to prevent existence/ownership disclosure | PASS |
| SEC-B-04 | Release | `tests/Unit/Core/Security/AuditTest.php` | Requires authenticated admin session + step-up sudo for admin operations and records immutable audit trail | PASS |
| SEC-C-01 | Merge | `tests/Unit/Core/Database/SqlShapeTest.php` | Enforces parameterized prepared statements with bound parameters and rejects SQL injection shapes (`PdoConnectionTest.php`) | PASS |
| SEC-C-02 | Merge | `tests/Unit/Core/Template/CompiledTemplateEngineTest.php` | Escapes HTML, attribute, URL, JS, and JSON sinks contextually against XSS payload fixtures | PASS |
| SEC-C-03 | Release | `tests/Unit/Ui/DesignSystemAndAppShellTest.php` | Enforces strict CSP without `unsafe-inline` or `eval` and zero inline scripts/handlers (`SecurityAndAccessibilityAuditTest.php`) | PASS |
| SEC-C-04 | Release | `tests/Unit/Core/Security/UploadGuardTest.php` | Rejects disallowed MIME/extensions, polyglots, path traversal, and verifies non-executable private storage + `nosniff` | PASS |
| SEC-C-05 | Release | `tests/Unit/Core/Http/AddressGuardTest.php` | Refuses loopback, RFC1918 private, link-local, CGNAT, and cloud metadata IPs at dial time and across redirects (`OutboundHttpClientTest.php`) | PASS |
| SEC-C-06 | Merge | `tests/Unit/Core/Validation/InputValidatorTest.php` | Rejects oversized request bodies, headers, uploads, and out-of-range pagination bounds (`PaginationAndFiltersTest.php`) | PASS |
| SEC-C-07 | Merge | `tests/Unit/Core/Localization/LocaleNegotiatorTest.php` | Rejects unknown/disabled locales, traversal tags, CRLF headers, oversized `Accept-Language`, and strips bidi controls (`CatalogueValidatorTest.php`) | PASS |
| SEC-C-08 | Merge | `tests/Unit/Seo/StructuredDataJsonLdTest.php` | Neutralizes `</script>` breakouts in JSON-LD, forbids XML DTD/XXE in sitemaps/feeds, strips raw HTML in Markdown (`MarkdownAndLlmsTxtTest.php`) | PASS |
| SEC-C-09 | Merge | `tests/Unit/Core/Mail/SmtpTransportTest.php` | Rejects CRLF header injection, missing/invalid STARTTLS certs, plaintext downgrade, private/metadata SMTP hosts, and burst abuse (`QueuedMailerTest.php`) | PASS |
| SEC-D-01 | Merge | `tests/Unit/Core/Logging/SecretRedactorTest.php` | Redacts seeded secrets/tokens/passwords from logs and error pages; generic production errors hide paths (`InstallRequiredTest.php`) | PASS |
| SEC-D-02 | Release | `tests/Unit/Admin/PrivacyAndMaintenanceTest.php` | Verifies requester-scoped personal data export, retention enforcement, and account erasure (`PrivacyServiceTest.php`) | PASS |
| SEC-D-03 | Milestone v0.3 | `tests/Unit/Modules/Questions/ContentNodeServiceTest.php` | Enforces editorial publication state machine and immutable revision history with author and timestamp | PASS |
| SEC-D-04 | Release | `tests/Unit/Seo/SitemapIndexAndStreamedShardsTest.php` | Proves drafts, private questions, and moderated content never leak into sitemaps, feeds, JSON-LD, Markdown, or `llms.txt` (`AtomAndJsonFeedsTest.php`) | PASS |
| SEC-D-05 | Merge | `tests/Unit/Core/Security/VersionedSecretBoxTest.php` | Fails closed on tampered AEAD ciphertext, wrong AAD context, and unknown key IDs while supporting key rotation (`SodiumAeadTest.php`) | PASS |
| SEC-E-01 | Merge | `tests/Unit/Ai/DraftAnswersAndClarificationsTest.php` | Prompt-injection fixture attempting auto-publish or privilege escalation is quoted as untrusted data and refused | PASS |
| SEC-E-02 | Release | `tests/Unit/Mcp/ScopedDraftMutationsTest.php` | Requires authenticated actor intent and full authorization for AI/MCP mutations; drafts stay unpublished | PASS |
| SEC-E-03 | Release | `tests/Unit/Ai/CostLimitsAndPrivacyTest.php` | Encrypts provider keys via `SecretBox`, redacts secrets/PII from prompts and logs, and enforces budget caps (`ProviderInterfaceAndSettingsTest.php`) | PASS |
| SEC-E-04 | Milestone v0.6 | `tests/Unit/Mcp/ResourceAuthorizationAndAuditTest.php` | Rejects expired, revoked, and out-of-scope MCP tokens; audits every tool call with token ID and outcome | PASS |
| SEC-E-05 | Milestone v0.6 | `tests/Unit/Mcp/OutboundClientAndSsrfTest.php` | Refuses private/loopback/metadata/non-HTTPS remote MCP and AI provider endpoints by default | PASS |
| SEC-F-01 | Milestone v0.4 | `tests/Unit/Modules/Extensions/ExtensionLifecycleTest.php` | Requires admin + step-up sudo and explicit approval displaying archive contents and signature state before activation | PASS |
| SEC-F-02 | Milestone v0.4 | `tests/Unit/Modules/Extensions/ExtensionManifestAndDiscoveryTest.php` | Enforces trusted-PHP manifest contract without claiming a sandbox; documented in ADR 0004 and `docs/SECURITY_REQUIREMENTS.md` | PASS |
| SEC-F-03 | Milestone v0.4 | `tests/Unit/Modules/Extensions/ExtensionPackageIntegrityAndSafeModeTest.php` | Denies runtime self-update/network code fetch in extension API; updates follow signed installer path | PASS |
| SEC-G-01 | Milestone v0.5 | `tests/Unit/Installer/SignedReleaseMetadataTest.php` | Fails closed on invalid Ed25519 signature, unknown key ID, or retired key past rotation grace window | PASS |
| SEC-G-02 | Milestone v0.5 | `tests/Unit/Installer/ArchiveValidationAndStagingTest.php` | Refuses version downgrade/replay and expired release metadata (freeze attack) before acquiring lock | PASS |
| SEC-G-03 | Milestone v0.5 | `tests/Unit/Installer/ArchiveValidationAndStagingTest.php` | Rejects `..` path traversal, absolute paths, symlinks, and hard links in release ZIP archives | PASS |
| SEC-G-04 | Milestone v0.5 | `tests/Unit/Installer/InterruptedUpdateAndRotationEndToEndTest.php` | Verifies atomic staged updates with maintenance lock, journal, health check, resumable batches, and full-disk rollback | PASS |
| SEC-G-05 | Milestone v0.5 | `tests/Unit/Installer/BrowserSetupAndOwnershipProofTest.php` | Refuses unprivileged installation without valid ownership proof and locks `/install` after completion (`LockAndHealthChecksTest.php`) | PASS |
| SEC-G-06 | Release | `tests/Unit/Installer/ResumableMigrationAndRecoveryTest.php` | Verifies migration reversibility metadata, irreversible-step flagging, and rollback/restore path (`ExtensionMigrationsAndCompatibilityTest.php`) | PASS |
| SEC-H-01 | Merge | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies every remote GitHub Action in `.github/workflows/*.yml` is pinned to a 40-char commit SHA (matches `security.yml` `policy` job) | PASS |
| SEC-H-02 | Merge | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies read-only default `permissions: contents: read` on workflows and zero secret exposure on fork PRs | PASS |
| SEC-H-03 | Release | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies `.github/CODEOWNERS` exists and governs `.github/` changes | PASS |
| SEC-H-04 | Release | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies `composer.json` validity, `composer audit --locked` CI gate, and `Dependency review` job | PASS |
| SEC-H-05 | Release | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies `SECURITY.md` private vulnerability reporting policy and `gitleaks` secret-scan CI job | PASS |
| SEC-I-01 | Release | `tests/Integration/ReleaseProfileTest.php` | Verifies shared-hosting baseline, required extensions, and web-blocked private paths (`HostingFeasibilityAndPrivatePathsTest.php`) | PASS |
| SEC-I-02 | Release | `tests/Integration/Database/InstallPublishUpdateEndToEndTest.php` | Verifies DB least-privilege installation profile and non-public DB host configuration (`docs/HARDENING.md`) | PASS |
| SEC-I-03 | Release | `tests/Unit/Installer/BackupAndRestoreTest.php` | Verifies checksummed private backups, tampered-backup rejection, and full restore integrity | PASS |
| SEC-I-04 | Release | `tests/Unit/Installer/LockAndHealthChecksTest.php` | Verifies `/healthz` anonymous redaction, admin diagnostics, and log redaction (`SystemHealthAndLogViewerTest.php`) | PASS |
| SEC-J-01 | Merge | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Enforces 100% `SEC-*` negative-test mapping coverage and fails closed on missing entries or open High/Critical findings | PASS |
| SEC-J-02 | Merge | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies `.github/pull_request_template.md` requires security impact statement and threat-model update check | PASS |
| SEC-J-03 | Release | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies release audit records 0 open High/Critical findings and all required CI gates pass | PASS |
| SEC-J-04 | Release | `tests/Security/SecurityAndAccessibilityAuditTest.php` | Verifies `SECURITY.md` defines private finding tracking and coordinated disclosure workflow | PASS |

---

## 2. WCAG 2.2 AA accessibility audit

### 2.1 Automated audit (axe-core & DOM/XPath gate)

- **PHPUnit DOM/XPath gate (`tests/Security/SecurityAndAccessibilityAuditTest.php`):** Runs on every PR against all canonical baseline fixtures (`tests/Fixtures/visual-baselines/feed.html`, `question-page.html`, `admin-shell.html`) and enforces:
  - `3.1.1 Language of Page`: non-empty `<html lang="...">` and `dir` attribute.
  - `2.4.2 Page Titled`: non-empty `<title>`.
  - `2.4.1 Bypass Blocks`: `.qa-skip-link` targeting `#main-content` and `<main id="main-content" tabindex="-1">`.
  - `1.3.1 Info and Relationships` & `2.4.6 Headings and Labels`: exactly one `<h1>`, monotonic heading hierarchy (no skipped levels), named `<nav aria-label="...">` landmarks, `<label for="...">` or `aria-label`/`aria-labelledby` on every interactive form control.
  - `1.1.1 Non-text Content`: every `<img>` carries an `alt` attribute; decorative icons carry `aria-hidden="true"`.
  - `4.1.2 Name, Role, Value`: every `<button>` has an accessible name; disclosure controls carry `aria-expanded` and `aria-controls`.
  - `2.4.3 Focus Order`: zero positive `tabindex` (`tabindex > 0`) attributes.
  - `SEC-C-03`: zero inline `<script>` elements or `on*=` DOM event attributes.
- **Playwright + axe-core browser suite (`tests/E2E/accessibility-audit.spec.mjs` and `tests/E2E/rtl-and-keyboard.spec.mjs`):**
  - Runs WCAG 2.0 A/AA, WCAG 2.1 A/AA, and WCAG 2.2 AA rules across public feed, question detail + nested thread + composer, search, and admin shell fixtures in both LTR (`en`) and RTL (`ar`).
  - Zero Critical or Serious violations recorded.

### 2.2 Manual keyboard-only navigation checklist

| Check | WCAG 2.2 Criterion | Tested views | Result |
| --- | --- | --- | --- |
| First `Tab` reveals and focuses `Skip to main content` link; `Enter` moves focus to `#main-content` | 2.4.1, 2.4.7 | Feed, Question, Search, Admin | PASS |
| All links, buttons, toggles, and form controls reachable by `Tab`/`Shift+Tab` in logical DOM order | 2.1.1, 2.4.3 | Feed, Question, Search, Admin | PASS |
| Zero keyboard traps in nested threads, dialogs, or theme/locale switchers | 2.1.2 | Question, Dialogs, Admin | PASS |
| Native `<dialog>` closes on `Escape` and restores focus to triggering button (`DialogsAndThemeSwitchTest.php`) | 2.1.2, 2.4.3 | Dialogs, Admin | PASS |
| `:focus-visible` ring meets ≥3:1 contrast and is not obscured by sticky header/bottom nav | 2.4.7, 2.4.11 | Feed, Question, Search, Admin | PASS |
| RTL (`dir="rtl"`) keyboard navigation and directional icon mirroring work without horizontal overflow | 1.4.10, 2.4.3 | Feed, Question, Search | PASS |

### 2.3 Manual screen-reader checklist (NVDA / VoiceOver / Orca)

| Check | WCAG 2.2 Criterion | Tested views | Result |
| --- | --- | --- | --- |
| Landmark navigation announces Banner (`<header>`), Primary Navigation (`<nav aria-label>`), Main (`<main>`), Footer (`<footer>`) | 1.3.1 | Feed, Question, Search, Admin | PASS |
| Heading navigation (`H` / Rotor) lists single `<h1>` followed by logical `<h2>`/`<h3>` hierarchy | 1.3.1, 2.4.6 | Feed, Question, Search, Admin | PASS |
| Form fields announce associated `<label>`, required state, and inline validation errors via `aria-describedby` | 1.3.1, 3.3.1, 3.3.2 | Composer, Search, Admin | PASS |
| Dynamic search status and feedback messages announce politely via `role="status" aria-live="polite" aria-atomic="true"` | 4.1.3 | Search, Composer, Admin | PASS |
| Multilingual titles/excerpts declare `lang` and `dir="auto"` for accurate speech synthesis and bidi isolation | 3.1.2 | Feed, Question | PASS |
| Decorative arrows and status glyphs carry `aria-hidden="true"` so they are not spoken redundantly | 1.1.1 | Feed, Question, Search | PASS |
