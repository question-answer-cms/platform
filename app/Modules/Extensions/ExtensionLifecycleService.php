<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Administrator-only, step-up-protected extension lifecycle manager (EXT-002).
 *
 * Enforces:
 * - Authenticated administrator role + valid sudo/step-up window on every transition (SEC-A-02, SEC-A-05).
 * - Dependency, version-constraint, and cycle checks before mutating state.
 * - Atomic artifact recompilation on every transition; if activation or update compilation fails,
 *   the previous state and previous compiled build remain serving untouched.
 * - Append-only audit logging for both successes and refusals (SEC-B-04).
 */
final class ExtensionLifecycleService
{
    private readonly DependencyResolver $resolver;

    public function __construct(
        private readonly ExtensionStateStore $store,
        private readonly ArtifactRecompiler $recompiler,
        private readonly AuditLogger $audit,
        ?DependencyResolver $resolver = null,
        private readonly ?Authorizer $authorizer = null,
    ) {
        $this->resolver = $resolver ?? new DependencyResolver();
    }

    /**
     * @throws LifecycleRejected
     */
    public function install(Actor $actor, ExtensionManifest $manifest, int $now): ExtensionRecord
    {
        $this->assertAdminStepUp($actor, 'extension.install', $manifest->id, $now);

        if ($this->store->find($manifest->id) !== null) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_ALREADY_INSTALLED,
                sprintf('extension "%s" is already installed', $manifest->id)
            );
        }

        $records = $this->store->all();
        $this->resolver->assertSatisfied($manifest, $records, requireActiveDependencies: false);

        $timestamp = gmdate('Y-m-d\TH:i:s\Z', $now);
        $record = new ExtensionRecord($manifest, ExtensionRecord::STATE_INSTALLED, $timestamp, $timestamp);

        $buildId = $this->recompileAtomically(
            $this->activeManifests($records),
            'extension.install',
            $actor,
            $manifest->id
        );

        $this->store->save($record);
        $this->audit->record('extension.install', $actor->userId, 'extension', $manifest->id, 'success', [
            'version' => $manifest->version,
            'type' => $manifest->type,
            'build_id' => $buildId,
        ]);

        return $record;
    }

    /**
     * @throws LifecycleRejected
     */
    public function activate(Actor $actor, string $extensionId, int $now): ExtensionRecord
    {
        $this->assertAdminStepUp($actor, 'extension.activate', $extensionId, $now);

        $existing = $this->store->find($extensionId);
        if ($existing === null) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_NOT_INSTALLED,
                sprintf('extension "%s" is not installed', $extensionId)
            );
        }

        if ($existing->isActive()) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_ALREADY_ACTIVE,
                sprintf('extension "%s" is already active', $extensionId)
            );
        }

        $records = $this->store->all();
        $this->resolver->assertSatisfied($existing->manifest, $records, requireActiveDependencies: true);

        $candidateActive = $this->activeManifests($records);
        $candidateActive[] = $existing->manifest;

        // Recompile BEFORE saving active state so a failed activation leaves the previous build serving.
        $buildId = $this->recompileAtomically($candidateActive, 'extension.activate', $actor, $extensionId);

        $updated = $existing->withState(ExtensionRecord::STATE_ACTIVE, gmdate('Y-m-d\TH:i:s\Z', $now));
        $this->store->save($updated);

        $this->audit->record('extension.activate', $actor->userId, 'extension', $extensionId, 'success', [
            'version' => $updated->manifest->version,
            'build_id' => $buildId,
        ]);

        return $updated;
    }

    /**
     * @throws LifecycleRejected
     */
    public function deactivate(Actor $actor, string $extensionId, int $now): ExtensionRecord
    {
        $this->assertAdminStepUp($actor, 'extension.deactivate', $extensionId, $now);

        $existing = $this->store->find($extensionId);
        if ($existing === null) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_NOT_INSTALLED,
                sprintf('extension "%s" is not installed', $extensionId)
            );
        }

        if (!$existing->isActive()) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_NOT_ACTIVE,
                sprintf('extension "%s" is not active', $extensionId)
            );
        }

        $records = $this->store->all();
        $activeDependents = $this->resolver->findDependents($extensionId, $records, activeOnly: true);
        if ($activeDependents !== []) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_ACTIVE_DEPENDENTS,
                sprintf(
                    'cannot deactivate "%s"; active extensions depend on it: %s',
                    $extensionId,
                    implode(', ', $activeDependents)
                )
            );
        }

        $candidateActive = $this->activeManifests($records, excludeId: $extensionId);
        $buildId = $this->recompileAtomically($candidateActive, 'extension.deactivate', $actor, $extensionId);

        $updated = $existing->withState(ExtensionRecord::STATE_INACTIVE, gmdate('Y-m-d\TH:i:s\Z', $now));
        $this->store->save($updated);

        $this->audit->record('extension.deactivate', $actor->userId, 'extension', $extensionId, 'success', [
            'version' => $updated->manifest->version,
            'build_id' => $buildId,
        ]);

        return $updated;
    }

    /**
     * @throws LifecycleRejected
     */
    public function update(Actor $actor, ExtensionManifest $newManifest, int $now): ExtensionRecord
    {
        $this->assertAdminStepUp($actor, 'extension.update', $newManifest->id, $now);

        $existing = $this->store->find($newManifest->id);
        if ($existing === null) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_NOT_INSTALLED,
                sprintf('extension "%s" is not installed', $newManifest->id)
            );
        }

        if (version_compare($newManifest->version, $existing->manifest->version, '<=')) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_DOWNGRADE_FORBIDDEN,
                sprintf(
                    'cannot update "%s" from "%s" to "%s"; version must increase',
                    $newManifest->id,
                    $existing->manifest->version,
                    $newManifest->version
                )
            );
        }

        $records = $this->store->all();
        $this->resolver->assertSatisfied($newManifest, $records, requireActiveDependencies: $existing->isActive());

        $brokenDependents = $this->resolver->findIncompatibleDependents($newManifest, $records);
        if ($brokenDependents !== []) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_INCOMPATIBLE_DEPENDENCY,
                sprintf(
                    'updating "%s" to "%s" breaks dependents: %s',
                    $newManifest->id,
                    $newManifest->version,
                    implode(', ', $brokenDependents)
                )
            );
        }

        $candidateActive = $this->activeManifests($records, excludeId: $newManifest->id);
        if ($existing->isActive()) {
            $candidateActive[] = $newManifest;
        }

        $buildId = $this->recompileAtomically($candidateActive, 'extension.update', $actor, $newManifest->id);

        $updated = $existing->withManifest($newManifest, gmdate('Y-m-d\TH:i:s\Z', $now));
        $this->store->save($updated);

        $this->audit->record('extension.update', $actor->userId, 'extension', $newManifest->id, 'success', [
            'from_version' => $existing->manifest->version,
            'to_version' => $newManifest->version,
            'build_id' => $buildId,
        ]);

        return $updated;
    }

    /**
     * @throws LifecycleRejected
     */
    public function uninstall(Actor $actor, string $extensionId, int $now): void
    {
        $this->assertAdminStepUp($actor, 'extension.uninstall', $extensionId, $now);

        $existing = $this->store->find($extensionId);
        if ($existing === null) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_NOT_INSTALLED,
                sprintf('extension "%s" is not installed', $extensionId)
            );
        }

        $records = $this->store->all();
        $dependents = $this->resolver->findDependents($extensionId, $records, activeOnly: false);
        if ($dependents !== []) {
            throw LifecycleRejected::because(
                LifecycleRejected::REASON_ACTIVE_DEPENDENTS,
                sprintf(
                    'cannot uninstall "%s"; installed extensions depend on it: %s',
                    $extensionId,
                    implode(', ', $dependents)
                )
            );
        }

        $candidateActive = $this->activeManifests($records, excludeId: $extensionId);
        $buildId = $this->recompileAtomically($candidateActive, 'extension.uninstall', $actor, $extensionId);

        $this->store->delete($extensionId);
        $this->audit->record('extension.uninstall', $actor->userId, 'extension', $extensionId, 'success', [
            'version' => $existing->manifest->version,
            'build_id' => $buildId,
        ]);
    }

    /**
     * @throws LifecycleRejected
     */
    private function assertAdminStepUp(Actor $actor, string $action, string $targetId, int $now): void
    {
        if (!$actor->isAuthenticated() || !$actor->hasRole('admin')) {
            $this->audit->record($action, $actor->userId, 'extension', $targetId, 'denied', [
                'reason' => LifecycleRejected::REASON_UNAUTHORIZED,
            ]);

            throw LifecycleRejected::because(
                LifecycleRejected::REASON_UNAUTHORIZED,
                'extension lifecycle actions require an authenticated administrator'
            );
        }

        if ($this->authorizer !== null && !$this->authorizer->allows($actor, $action, 'extension')) {
            $this->audit->record($action, $actor->userId, 'extension', $targetId, 'denied', [
                'reason' => LifecycleRejected::REASON_UNAUTHORIZED,
            ]);

            throw LifecycleRejected::because(
                LifecycleRejected::REASON_UNAUTHORIZED,
                sprintf('actor is not authorized for "%s"', $action)
            );
        }

        if (!$actor->hasValidSudo($now)) {
            $this->audit->record($action, $actor->userId, 'extension', $targetId, 'denied', [
                'reason' => LifecycleRejected::REASON_STEP_UP_REQUIRED,
            ]);

            throw LifecycleRejected::because(
                LifecycleRejected::REASON_STEP_UP_REQUIRED,
                'extension lifecycle actions require recent step-up re-authentication'
            );
        }
    }

    /**
     * @param list<ExtensionManifest> $activeManifests
     *
     * @throws LifecycleRejected
     */
    private function recompileAtomically(
        array $activeManifests,
        string $action,
        Actor $actor,
        string $targetId,
    ): string {
        try {
            return $this->recompiler->recompile($activeManifests);
        } catch (\Throwable $e) {
            $this->audit->record($action, $actor->userId, 'extension', $targetId, 'failure', [
                'reason' => LifecycleRejected::REASON_RECOMPILE_FAILED,
            ]);

            throw LifecycleRejected::because(
                LifecycleRejected::REASON_RECOMPILE_FAILED,
                'atomic artifact recompilation failed; previous build remains active',
                $e
            );
        }
    }

    /**
     * @param array<string, ExtensionRecord> $records
     *
     * @return list<ExtensionManifest>
     */
    private function activeManifests(array $records, ?string $excludeId = null): array
    {
        $active = [];

        foreach ($records as $id => $record) {
            if ($id === $excludeId || !$record->isActive()) {
                continue;
            }
            $active[] = $record->manifest;
        }

        return $active;
    }
}
