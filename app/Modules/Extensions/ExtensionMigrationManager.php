<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Executes namespaced extension migrations with pre-install core/PHP compatibility checks
 * and manifest-declared keep-or-rollback uninstall handling (EXT-005).
 */
final class ExtensionMigrationManager
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
        private readonly ExtensionMigrationLedger $ledger,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Verify core and PHP runtime compatibility before installing or migrating an extension.
     *
     * @throws ManifestRejected
     */
    public function assertCompatibleBeforeInstall(
        ExtensionManifest $manifest,
        string $coreVersion,
        string $phpVersion,
    ): void {
        if (!VersionConstraint::matches($coreVersion, $manifest->coreConstraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INCOMPATIBLE_CORE,
                sprintf('extension "%s" requires core "%s", running "%s"', $manifest->id, $manifest->coreConstraint, $coreVersion)
            );
        }

        if (!VersionConstraint::matches($phpVersion, $manifest->phpConstraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INCOMPATIBLE_PHP,
                sprintf('extension "%s" requires PHP "%s", running "%s"', $manifest->id, $manifest->phpConstraint, $phpVersion)
            );
        }
    }

    /**
     * Run pending migrations for an extension after checking core/PHP compatibility.
     *
     * @param list<Migration> $migrations
     *
     * @return list<string> Newly applied namespaced migration versions.
     *
     * @throws ManifestRejected
     */
    public function migrateForInstall(
        ExtensionManifest $manifest,
        array $migrations,
        string $coreVersion,
        string $phpVersion,
        ?string $actorUserId = null,
    ): array {
        $this->assertCompatibleBeforeInstall($manifest, $coreVersion, $phpVersion);
        ExtensionMigrationPolicy::forManifest($manifest);

        if ($manifest->type === 'languages' && $migrations !== []) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT,
                sprintf('language pack "%s" is data-only and cannot ship database migrations', $manifest->id)
            );
        }

        $alreadyApplied = $this->ledger->appliedVersions($manifest->id);
        $appliedNow = [];

        foreach ($migrations as $migration) {
            $namespaced = new NamespacedExtensionMigration($manifest->id, $migration);

            if (in_array($namespaced->version(), $alreadyApplied, true)) {
                continue;
            }

            $this->transactions->run(function () use ($namespaced, $manifest): void {
                $namespaced->up($this->connection);
                $this->ledger->recordApplied($manifest->id, $namespaced->version());
            });

            $appliedNow[] = $namespaced->version();
        }

        $this->audit?->record('extension.migrate', $actorUserId, 'extension', $manifest->id, 'success', [
            'applied_count' => count($appliedNow),
        ]);

        return $appliedNow;
    }

    /**
     * Keep or roll back applied extension migrations on uninstall as declared by the manifest.
     *
     * @param list<Migration> $migrations
     *
     * @return array{policy: string, rolledBack: list<string>, kept: list<string>}
     *
     * @throws ManifestRejected
     * @throws LifecycleRejected When rollback is declared but an applied migration is irreversible (SEC-G-06).
     */
    public function handleUninstall(
        ExtensionManifest $manifest,
        array $migrations,
        ?string $actorUserId = null,
    ): array {
        $policy = ExtensionMigrationPolicy::forManifest($manifest);
        $applied = $this->ledger->appliedVersions($manifest->id);

        if ($policy === ExtensionMigrationPolicy::POLICY_KEEP) {
            $this->audit?->record('extension.uninstall_migrations', $actorUserId, 'extension', $manifest->id, 'success', [
                'policy' => $policy,
                'kept_count' => count($applied),
            ]);

            return [
                'policy' => $policy,
                'rolledBack' => [],
                'kept' => $applied,
            ];
        }

        $byVersion = [];
        foreach ($migrations as $migration) {
            $namespaced = new NamespacedExtensionMigration($manifest->id, $migration);
            $byVersion[$namespaced->version()] = $namespaced;
        }

        $reverseApplied = array_reverse($applied);

        // Pre-validate reversibility of every applied migration before executing any down() (SEC-G-06).
        foreach ($reverseApplied as $version) {
            if (!isset($byVersion[$version]) || !$byVersion[$version]->isReversible()) {
                $this->audit?->record('extension.uninstall_migrations', $actorUserId, 'extension', $manifest->id, 'denied', [
                    'policy' => $policy,
                    'irreversible_version' => $version,
                ]);

                throw LifecycleRejected::because(
                    LifecycleRejected::REASON_RECOMPILE_FAILED,
                    sprintf('cannot roll back irreversible or missing migration "%s"', $version)
                );
            }
        }

        $rolledBack = [];
        foreach ($reverseApplied as $version) {
            $namespaced = $byVersion[$version];
            $this->transactions->run(function () use ($namespaced, $manifest): void {
                $namespaced->down($this->connection);
                $this->ledger->recordRolledBack($manifest->id, $namespaced->version());
            });
            $rolledBack[] = $version;
        }

        $this->audit?->record('extension.uninstall_migrations', $actorUserId, 'extension', $manifest->id, 'success', [
            'policy' => $policy,
            'rolled_back_count' => count($rolledBack),
        ]);

        return [
            'policy' => $policy,
            'rolledBack' => $rolledBack,
            'kept' => [],
        ];
    }
}
