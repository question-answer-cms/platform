# QuestionAnswer CMS v1.0.0 — Release Notes, SBOM & Recovery Evidence (`REL-005`)

**Release version:** `1.0.0`  
**Release date:** 2026-12-22  
**Target runtime:** PHP 8.5 LTS, MySQL 8.4 LTS or MariaDB 10.11 LTS, stock shared hosting (no Node, Redis, APCu, Docker, SSH, or persistent daemon required)  
**Automated verification:** `tests/Integration/SignedReleaseSbomAndRecoveryTest.php`

---

## 1. Signed release artifacts, checksums, and SBOM (`SEC-G-01`, `SEC-H-04`)

Every v1.0.0 release distribution ships four integrity-linked artifacts produced by `ReleaseArchiveBuilder` and `SodiumEd25519ReleaseSigner`:

| Artifact | Purpose | Verification control |
| --- | --- | --- |
| `qacms-1.0.0.zip` | Production archive with classmap-authoritative autoloader and compiled artifacts (zero `tests/`, `tools/`, `docs/`, `.git/`, or `.env`) | `ReleaseArchiveBuilder::verifyChecksumFile()` + `ReleaseArchiveStager` |
| `qacms-1.0.0.zip.sha256` | SHA-256 digest of the release ZIP | `sha256sum -c qacms-1.0.0.zip.sha256` |
| `qacms-1.0.0.metadata.json` | Ed25519-signed release metadata envelope (version, `min_core_version`, `min_php_version`, `expires_at`, `sha256`, `size_bytes`, `key_id`, `signature`) | `SignedReleaseMetadataVerifier` against pinned `TrustedReleaseKeyring` |
| `qacms-1.0.0.sbom.cdx.json` | CycloneDX 1.5 JSON Software Bill of Materials listing runtime components and licenses | Validated against CycloneDX 1.5 structure and `SHA256SUMS` |

### Operator verification commands

```bash
# 1. Verify SHA-256 checksums for ZIP, metadata, and SBOM
sha256sum -c SHA256SUMS

# 2. Verify Ed25519 signature against the pinned release public key
#    (executed automatically by SignedReleaseMetadataVerifier during AdminUpdaterController::startUpdate)
```

---

## 2. Database migrations & irreversible migrations (`SEC-G-06`)

All **29** core schema migrations in `database/migrations.php` (`0001` through `0029`) have been audited and verified reversible on both MySQL 8.4 and MariaDB 10.11 (`tests/Integration/Database/SchemaTest.php::testDownReversesTheWholeSchema`):

- **Irreversible migrations in v1.0.0:** **None** (all 29 core migrations implement `isReversible() === true` with verified `down()` paths).
- **Upgrade policy:** Any future release introducing an irreversible migration (`isReversible() === false`) MUST name the migration version explicitly in this section alongside a mandatory pre-upgrade backup and manual restore procedure.

---

## 3. Reference-host backup and restore recovery evidence (`SEC-I-03`)

Restore from backup has been demonstrated and automated on the reference shared-hosting profile (`PHP 8.5`, `128M` memory limit, stock OPcache, no APCu/Redis, private `storage/backups/` outside the document root) in `tests/Integration/SignedReleaseSbomAndRecoveryTest.php::testReferenceHostBackupAndRestoreDemonstratesBitExactRecovery`:

1. **Pre-upgrade backup:** `UpdateBackupService::beginBackup()` + `stepBackup()` snapshots all application files and database tables (`content_nodes`, `settings`, `users`) into private `storage/backups/<id>/` with per-file SHA-256 hashes, per-table SHA-256 hashes, and an aggregate `manifestChecksum`.
2. **Simulated failed upgrade / data corruption:** Application files (`app/Version.php`, `public/index.php`) are overwritten and database rows are mutated/deleted.
3. **Verified restore:** `UpdateBackupService::restoreBackup()` first validates every checksum via `verifyBackup()` and then restores every file and database table bit-for-bit to its pre-upgrade state.
4. **Fail-closed tamper check (`SEC-J-01`):** Mutating a single byte of a backed-up file or manifest causes `UpdateBackupService::restoreBackup()` to throw `BackupException` (`REASON_CORRUPT_BACKUP`) before modifying any live application file or database table.
