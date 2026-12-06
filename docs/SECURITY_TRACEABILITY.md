# Security traceability

Two directions, both required by `GOV-008`:

- **Every abuse case maps to at least one requirement.** An abuse case without a control is an accepted risk, and accepted risks are not allowed to be accidental.
- **Every requirement maps to at least one planned task.** A control with no task that implements it is a wish.

The sources are [the threat model](THREAT_MODEL.md) for abuse cases, [security requirements](SECURITY_REQUIREMENTS.md) for `SEC-*` identifiers, and [`backlog/tasks.json`](../backlog/tasks.json) for task identifiers. This page adds no new policy; it makes the existing policy checkable.

## Abuse case → requirement

Abuse case numbers are those in [the threat model](THREAT_MODEL.md).

| # | Abuse case | Requirements |
| --- | --- | --- |
| 1 | Content as instruction | SEC-E-01, SEC-E-02, SEC-E-03 |
| 2 | Scope used as authorization | SEC-B-02 |
| 3 | Extension install as remote code execution | SEC-F-01, SEC-F-02, SEC-F-03 |
| 4 | Archive traversal at install or update | SEC-G-03 |
| 5 | SSRF from import or fetch | SEC-C-05 |
| 6 | Stored XSS through authoring fields | SEC-C-02, SEC-C-03 |
| 7 | Export and backup leakage | SEC-D-02, SEC-I-03 |
| 8 | Shared-host encroachment | SEC-I-01, SEC-D-05 |
| 9 | CI as an exfiltration path | SEC-H-01, SEC-H-02, SEC-H-03 |
| 10 | Dependency substitution | SEC-H-04, SEC-H-05 |
| 11 | Answer poisoning | SEC-D-03 |
| 12 | Secret echoes | SEC-D-01 |
| 13 | Translation poisoning and direction spoofing | SEC-D-03, SEC-C-07, SEC-C-02 |
| 14 | Artifact leakage and SEO poisoning | SEC-D-04, SEC-C-08 |
| 15 | MFA bypass, TOTP replay, passkey cloning, reset takeover | SEC-A-05, SEC-A-07, SEC-A-08, SEC-D-05 |
| 16 | SMTP header injection, TLS downgrade, relay SSRF, email bombing | SEC-C-09, SEC-D-01, SEC-D-05 |
| 17 | Installer takeover | SEC-G-05, SEC-A-04 |
| 18 | Writable code and compiled-artifact poisoning | SEC-G-01, SEC-C-04, SEC-F-03 |
| 19 | Cache poisoning through unkeyed input | SEC-D-04, SEC-C-06 |
| 20 | Update freeze and rollback | SEC-G-02, SEC-G-01 |
| 21 | This site's content as instructions to other agents | SEC-E-01, SEC-D-03 |

All 21 abuse cases are covered; none is an accepted risk.

## Requirement → planned task

| Requirement | Coverage | Task |
| --- | --- | --- |
| SEC-A-01 | Password hashing and rehash-on-login | `SEC-001` |
| SEC-A-02 | Session ID regeneration and timeouts | `SEC-002` |
| SEC-A-03 | Cookie attributes | `SEC-002` |
| SEC-A-04 | Uniform failures, throttling, no enumeration | `SEC-001`, `SEC-005` |
| SEC-A-05 | TOTP, `pending_mfa`, step-up | `SEC-007` |
| SEC-A-06 | CSRF on cookie-authenticated changes | `SEC-004` |
| SEC-A-07 | WebAuthn/FIDO2 passkeys | `SEC-011` |
| SEC-A-08 | Verification, reset and email-change tokens | `SEC-007`, `MAIL-003` |
| SEC-B-01 | Object-level authorization | `SEC-003` |
| SEC-B-02 | Scopes constrain, never authorize | `SEC-003`, `API-002`, `MCP-003` |
| SEC-B-03 | Identifier enumeration | `SEC-003` |
| SEC-B-04 | Audited administrative operations | `SEC-003`, `SEC-009`, `ADMIN-003` |
| SEC-C-01 | Prepared statements only | `DB-001`, `DB-004` |
| SEC-C-02 | Contextual output escaping | `CORE-008` |
| SEC-C-03 | CSP without inline script | `SEC-004` |
| SEC-C-04 | Upload validation and non-executable storage | `SEC-006` |
| SEC-C-05 | SSRF-safe egress | `SEC-012` |
| SEC-C-06 | Request, header and pagination bounds | `CORE-003`, `SEC-005` |
| SEC-C-07 | Locale allow-list and bounded `Accept-Language` | `I18N-002`, `I18N-003` |
| SEC-C-08 | JSON-LD and XML serialization safety | `SEO-003`, `SEO-005`, `SEO-006`, `SEO-007` |
| SEC-C-09 | Mail header injection, TLS and SSRF | `MAIL-001`, `MAIL-002` |
| SEC-D-01 | Log and error redaction | `LOG-002` |
| SEC-D-02 | Retention, export and deletion | `SEC-008` |
| SEC-D-03 | Editorial verification and revision history | `QA-007` |
| SEC-D-04 | Public-artifact leakage | `SEO-002`, `SEO-005`, `SEO-006`, `SEO-007` |
| SEC-D-05 | `SecretBox` AEAD and key rotation | `SEC-010` |
| SEC-E-01 | Retrieved content and model output are untrusted | `AI-003`, `MCP-002`, `MCP-003` |
| SEC-E-02 | AI-proposed mutations need actor intent and authorization | `AI-003`, `MCP-004` |
| SEC-E-03 | Provider credentials encrypted, scoped, revocable | `AI-001`, `AI-002` |
| SEC-E-04 | MCP token expiry, scopes and revocation | `MCP-001`, `MCP-003` |
| SEC-E-05 | Provider egress through the SSRF controls | `AI-001`, `MCP-005` |
| SEC-F-01 | Administrator-only extension install | `EXT-001`, `EXT-006` |
| SEC-F-02 | Extensions documented as trusted code | `EXT-001`, `EXT-006` |
| SEC-F-03 | No runtime self-update | `EXT-006` |
| SEC-G-01 | Signed metadata and pinned keys | `UPD-001` |
| SEC-G-02 | Replay, downgrade and expiry refusal | `UPD-001` |
| SEC-G-03 | Archive traversal and link refusal | `UPD-002`, `EXT-006` |
| SEC-G-04 | Atomic staged update with journal | `UPD-004`, `UPD-005` |
| SEC-G-05 | Installation authorization and integrity | `INS-002`, `INS-005` |
| SEC-G-06 | Migration reversibility | `DB-002`, `UPD-005` |
| SEC-H-01 | Commit-pinned actions | `TEST-001` |
| SEC-H-02 | Least-privilege workflow permissions | `TEST-001` |
| SEC-H-03 | CODEOWNERS review for `.github/` | `GOV-002`, `SEC-009` |
| SEC-H-04 | Locked dependencies, review and SBOM | `TEST-001`, `REL-005` |
| SEC-H-05 | Secret scanning, push protection, private reporting | `TEST-001` |
| SEC-I-01 | Hardening baseline applied | `INS-001`, `REL-003` |
| SEC-I-02 | Least-privilege database account | `INS-001`, `DB-001` |
| SEC-I-03 | Encrypted, off-site, restore-tested backups | `UPD-003`, `ADMIN-006` |
| SEC-I-04 | Health checks, redaction and alerting | `ADMIN-005`, `LOG-004` |
| SEC-J-01 | A fail-closed negative test per control | `TEST-001`, `SEC-009` |
| SEC-J-02 | Security impact statement and threat-model update | `GOV-003`, `SEC-009` |
| SEC-J-03 | Release gate: no unresolved high or critical finding | `REL-002`, `REL-005` |
| SEC-J-04 | Private handling and disclosure of findings | `REL-002` |

All 53 requirements map to at least one task.

## Gaps and how they are handled

- **Some controls are repository operations, not code.** SEC-H-01, SEC-H-02, SEC-H-05 and SEC-J-03 are largely enforced by settings and workflows rather than by a PHP task; `TEST-001` and `REL-005` carry them, and [GitHub setup](GITHUB_SETUP.md) records the settings.
- **Two requirements were satisfied while this traceability was written.** SEC-H-03 and SEC-J-02 are covered by `GOV-002` and `GOV-003`, which are already accepted, so their task row points at delivered work rather than future work.
- **A requirement can be shared by several tasks and still fail.** The mapping proves a plan exists, not that a control works: `SEC-J-01` is what turns each control into a negative test, and the gate column in [security requirements](SECURITY_REQUIREMENTS.md) says when that must be true.

## Keeping this current

Adding an abuse case requires a requirement row here in the same pull request. Adding a requirement requires a task row, or an explicit note that it is covered by repository settings. Removing a task that a requirement depends on is a security change, not a planning change, and must be stated in the pull request body under `SEC-J-02`.
