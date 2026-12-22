# v1.0 Alpha & Beta Feedback, Triage, and Regression Register (`REL-004`)

**Release target:** v1.0.0  
**Triage cutoff:** 2026-12-22  
**Issue intake template:** `.github/ISSUE_TEMPLATE/alpha-beta-feedback.yml`  
**Automated enforcement:** `tests/Integration/AlphaBetaRegressionGateTest.php`

Every pre-release finding from alpha and beta builds is triaged into an issue/PR record and resolved either with a **fix + named regression test** or a **time-bounded waiver with an owner and an expiry** (never silently dropped).

---

## 1. Alpha & beta tester builds

| Build | Distribution scope | Environments tested | Status |
| --- | --- | --- | --- |
| `v1.0.0-alpha.1` | Internal maintainers & contributor test hosts | PHP 8.5, MySQL 8.4, MariaDB 10.11, reference shared-host profile | Completed |
| `v1.0.0-beta.1` | Early-adopter testers & CI integration matrix | PHP 8.5 (`128M`, stock OPcache, no APCu/Redis), MySQL 8.4, MariaDB 10.11, LTR/RTL | Completed |

---

## 2. Triaged feedback & regression register

| ID | Build | Summary | Resolution | Regression test file | Ref |
| --- | --- | --- | --- | --- | --- |
| REG-001 | `v1.0.0-alpha.1` | Admin integrations view toggle value and button label must escape strictly through `Escaper` | fixed | `tests/Unit/Modules/Admin/IntegrationSettingsTest.php` | PR #165 |
| REG-002 | `v1.0.0-alpha.1` | Runtime `settings.value` column enforces strict JSON validity on MySQL 8.4 and MariaDB 10.11 | fixed | `tests/Integration/Database/InstallPublishUpdateEndToEndTest.php` | PR #166 |
| REG-003 | `v1.0.0-alpha.1` | Questions created via `QuestionService::create()` stay `draft` until explicit `publish()` | fixed | `tests/Integration/Database/QuestionServiceTest.php` | PR #166 |
| REG-004 | `v1.0.0-beta.1` | `SodiumEd25519ReleaseSigner` rejects hex-encoded keys; raw 64-byte secret key enforced fail-closed | fixed | `tests/Unit/Installer/SignedReleaseMetadataTest.php` | PR #166 |
| REG-005 | `v1.0.0-beta.1` | Shared-host CI runner preloaded `apcu`; explicitly disabled `:apcu` and `:redis` to enforce baseline | fixed | `tests/Integration/ReleaseProfileTest.php` | PR #166 |
| REG-006 | `v1.0.0-beta.1` | `McpConformanceSuite` compatibility assertions for pinned MCP `2025-03-26` Streamable HTTP transport | fixed | `tests/Unit/Mcp/ConformanceAndCompatibilityTest.php` | PR #164 |
| REG-007 | `v1.0.0-beta.1` | 40% pseudo-localization width expansion and 100% default-locale completeness gate in CI | fixed | `tests/Unit/I18n/PseudoLocalizationAndCompletenessGateTest.php` | PR #167 |

**Open Critical / High regressions:** **0**

---

## 3. Active waivers register

Per [TESTING.md](TESTING.md) and [SECURITY_REQUIREMENTS.md](SECURITY_REQUIREMENTS.md), any waived non-blocking item records its reason, owner, and expiry date, and expires automatically at the next milestone (`v1.1.0`). Zero High or Critical security findings are waived.

| Waiver ID | Scope | Reason | Owner | Expiry | Status |
| --- | --- | --- | --- | --- | --- |
| WVR-001 | Field INP (≤ 100 ms) RUM metric | Real-user field INP requires post-launch traffic; lab TBT (0 ms vs ≤ 50 ms) is enforced in pre-release Lighthouse gate | Performance workstream lead | 2027-03-31 | active |
| WVR-002 | Windows NTFS `cache.write` dev-host p95 (2.60 ms vs 1.54 ms Linux SSD) | Synchronous NTFS atomic rename overhead on local Windows dev machines; hot cached-hit `cache.read` p95 (0.24 ms) stays well within budget | Performance workstream lead | 2027-03-31 | active |
