<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Security\AuditLogger;
use Throwable;

/**
 * Coordinates MaintenanceLock and UpdateJournal so each update step is recorded atomically,
 * interrupted updates resume from the next pending step, failures roll back cleanly, and
 * only one update runs at a time (UPD-004).
 */
final class UpdateStepCoordinator
{
    public function __construct(
        private readonly MaintenanceLock $lock,
        private readonly UpdateJournal $journal,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Start a new update under the exclusive maintenance lock and initialize its journal.
     *
     * @return array{lockToken: string, state: UpdateJournalState}
     *
     * @throws UpdateLockException
     */
    public function start(
        string $updateId,
        string $fromVersion,
        string $targetVersion,
        string $backupDir,
        int $now,
    ): array {
        $lockToken = $this->lock->acquire($updateId, $now);
        $state = $this->journal->begin($updateId, $fromVersion, $targetVersion, $backupDir, $now);

        $this->audit?->record('updater.started', null, 'update', $updateId, 'success', [
            'from' => $fromVersion,
            'target' => $targetVersion,
        ]);

        return ['lockToken' => $lockToken, 'state' => $state];
    }

    /**
     * Execute the next pending step (resuming from the persisted journal), or finalize when all steps are done.
     * On step failure, invokes $onRollback, marks the journal rolled_back, and releases the maintenance lock.
     *
     * @param array<string, callable(UpdateJournalState): void> $stepHandlers
     * @param callable(UpdateJournalState, Throwable): void     $onRollback
     *
     * @throws UpdateLockException
     */
    public function advanceOneStep(
        string $lockToken,
        array $stepHandlers,
        callable $onRollback,
        int $now,
    ): UpdateJournalState {
        $this->lock->assertHeldBy($lockToken, $now);
        $state = $this->journal->load();

        if ($state === null) {
            throw UpdateLockException::because(UpdateLockException::REASON_CORRUPT_JOURNAL, 'no active update journal found');
        }

        $nextStep = $state->nextPendingStep();
        if ($nextStep === null) {
            $done = $this->journal->markCompleted($state, $now);
            $this->lock->release($lockToken);
            $this->audit?->record('updater.completed', null, 'update', $done->updateId, 'success');

            return $done;
        }

        $state = $this->journal->recordStepStarted($state, $nextStep, $now);

        try {
            if (isset($stepHandlers[$nextStep])) {
                ($stepHandlers[$nextStep])($state);
            }
        } catch (Throwable $e) {
            $onRollback($state, $e);
            $rolledBack = $this->journal->markRolledBack($state, $e->getMessage(), $now);
            $this->lock->release($lockToken);
            $this->audit?->record('updater.rolled_back', null, 'update', $rolledBack->updateId, 'failed', [
                'step' => $nextStep,
            ]);

            return $rolledBack;
        }

        $state = $this->journal->recordStepCompleted($state, $nextStep, $now);

        if ($state->nextPendingStep() === null) {
            $state = $this->journal->markCompleted($state, $now);
            $this->lock->release($lockToken);
            $this->audit?->record('updater.completed', null, 'update', $state->updateId, 'success');
        }

        return $state;
    }
}
