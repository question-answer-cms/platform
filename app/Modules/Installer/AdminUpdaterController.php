<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;

/**
 * Administrator updater controller enforcing admin + step-up re-authentication, preflight checks,
 * signed manual ZIP fallback, and documented non-UI recovery steps (UPD-006).
 */
final class AdminUpdaterController
{
    public function __construct(
        private readonly SignedReleaseMetadataVerifier $metadataVerifier,
        private readonly ReleaseArchiveStager $stager,
        private readonly MaintenanceLock $lock,
        private readonly UpdateStepCoordinator $coordinator,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Build the admin updater dashboard view showing available update, release notes, preflight, and recovery steps.
     *
     * @throws UpdaterAccessDenied
     */
    public function viewStatus(
        Actor $actor,
        string $currentVersion,
        ?string $rawSignedMetadataJson,
        PreflightReport $preflight,
        int $now,
        string $currentPhpVersion = PHP_VERSION,
    ): AdminUpdaterView {
        $this->assertAdmin($actor, 'updater.view');

        $available = null;
        if ($rawSignedMetadataJson !== null && trim($rawSignedMetadataJson) !== '') {
            $verified = $this->metadataVerifier->verify(
                $rawSignedMetadataJson,
                $now,
                $currentVersion,
                $currentPhpVersion,
            );

            if (version_compare($verified->version, $currentVersion, '>')) {
                $available = $verified;
            }
        }

        return new AdminUpdaterView(
            currentVersion: $currentVersion,
            availableRelease: $available,
            preflight: $preflight,
            maintenanceActive: $this->lock->isActive($now),
            recoverySteps: self::recoveryRunbook(),
        );
    }

    /**
     * Start an update after verifying administrator role, active step-up re-authentication,
     * passing preflight, and valid signed release metadata.
     *
     * @return array{lockToken: string, metadata: ReleaseMetadata, state: UpdateJournalState}
     *
     * @throws UpdaterAccessDenied
     * @throws ReleaseMetadataRejected
     * @throws ReleaseArchiveRejected
     * @throws UpdateLockException
     */
    public function startUpdate(
        Actor $actor,
        string $updateId,
        string $currentVersion,
        string $rawSignedMetadataJson,
        PreflightReport $preflight,
        string $backupDir,
        int $now,
        string $currentPhpVersion = PHP_VERSION,
    ): array {
        $this->assertAdminWithStepUp($actor, $now, 'updater.start');

        if (!$preflight->canInstall()) {
            throw new RuntimeException('Cannot start update while hosting preflight checks are failing.');
        }

        $metadata = $this->metadataVerifier->verify(
            $rawSignedMetadataJson,
            $now,
            $currentVersion,
            $currentPhpVersion,
        );
        $this->stager->assertNotDowngrade($currentVersion, $metadata);

        $started = $this->coordinator->start($updateId, $currentVersion, $metadata->version, $backupDir, $now);

        $this->audit?->record('updater.admin.start', $actor->userId, 'update', $updateId, 'success', [
            'target_version' => $metadata->version,
        ]);

        return [
            'lockToken' => $started['lockToken'],
            'metadata' => $metadata,
            'state' => $started['state'],
        ];
    }

    /**
     * Manual fallback: accept an administrator-uploaded signed ZIP and signed metadata JSON,
     * enforcing full Ed25519 signature, non-downgrade, SHA-256, and traversal checks before staging.
     *
     * @throws UpdaterAccessDenied
     * @throws ReleaseMetadataRejected
     * @throws ReleaseArchiveRejected
     */
    public function stageManualUpload(
        Actor $actor,
        string $currentVersion,
        string $rawSignedMetadataJson,
        string $uploadedZipPath,
        string $stagingDir,
        int $now,
        string $currentPhpVersion = PHP_VERSION,
    ): StagedRelease {
        $this->assertAdminWithStepUp($actor, $now, 'updater.manual_upload');

        $metadata = $this->metadataVerifier->verify(
            $rawSignedMetadataJson,
            $now,
            $currentVersion,
            $currentPhpVersion,
        );

        $staged = $this->stager->stageZipFile($uploadedZipPath, $metadata, $stagingDir, $currentVersion);

        $this->audit?->record('updater.manual_upload.staged', $actor->userId, 'release', $metadata->version, 'success', [
            'files' => count($staged->extractedFiles),
        ]);

        return $staged;
    }

    /**
     * Documented recovery steps that work directly from private storage without the admin UI.
     *
     * @return list<string>
     */
    public static function recoveryRunbook(): array
    {
        return [
            'Inspect storage/private/update-journal.json to locate the active backupDir.',
            'Run RestoreCommand against backupDir and the application root to verify checksums and restore files and database tables.',
            'Remove storage/private/maintenance.lock only after RestoreCommand exits with code 0.',
            'Create config/safe_mode.lock if an extension prevents booting after recovery.',
        ];
    }

    /**
     * @throws UpdaterAccessDenied
     */
    private function assertAdmin(Actor $actor, string $action): void
    {
        if (!$actor->isAuthenticated()) {
            $this->audit?->record($action, null, 'updater', 'admin', 'denied', ['reason' => UpdaterAccessDenied::REASON_UNAUTHENTICATED]);

            throw UpdaterAccessDenied::because(
                UpdaterAccessDenied::REASON_UNAUTHENTICATED,
                'Authentication is required to access the updater.',
            );
        }

        if (!$actor->hasRole('admin')) {
            $this->audit?->record($action, $actor->userId, 'updater', 'admin', 'denied', ['reason' => UpdaterAccessDenied::REASON_NOT_ADMIN]);

            throw UpdaterAccessDenied::because(
                UpdaterAccessDenied::REASON_NOT_ADMIN,
                'Administrator role is required to access the updater.',
            );
        }
    }

    /**
     * @throws UpdaterAccessDenied
     */
    private function assertAdminWithStepUp(Actor $actor, int $now, string $action): void
    {
        $this->assertAdmin($actor, $action);

        if ($actor->sudoUntil === null || $actor->sudoUntil < $now) {
            $this->audit?->record($action, $actor->userId, 'updater', 'admin', 'denied', ['reason' => UpdaterAccessDenied::REASON_STEP_UP_REQUIRED]);

            throw UpdaterAccessDenied::because(
                UpdaterAccessDenied::REASON_STEP_UP_REQUIRED,
                'Recent step-up re-authentication is required before starting or staging an update.',
            );
        }
    }
}
