<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use JsonException;

/**
 * Crash-safe atomic file-backed update journal (UPD-004).
 */
final class UpdateJournal
{
    public function __construct(
        private readonly string $journalFilePath,
    ) {
    }

    public function load(): ?UpdateJournalState
    {
        if (!is_file($this->journalFilePath)) {
            return null;
        }

        $raw = file_get_contents($this->journalFilePath);
        if (!is_string($raw) || trim($raw) === '') {
            throw UpdateLockException::because(UpdateLockException::REASON_CORRUPT_JOURNAL, 'journal file is empty');
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw UpdateLockException::because(UpdateLockException::REASON_CORRUPT_JOURNAL, 'journal JSON is malformed');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw UpdateLockException::because(UpdateLockException::REASON_CORRUPT_JOURNAL, 'journal root must be an object');
        }

        /** @var array<string, mixed> $decoded */
        return UpdateJournalState::fromArray($decoded);
    }

    public function begin(
        string $updateId,
        string $fromVersion,
        string $targetVersion,
        string $backupDir,
        int $now,
    ): UpdateJournalState {
        $state = new UpdateJournalState(
            updateId: $updateId,
            fromVersion: $fromVersion,
            targetVersion: $targetVersion,
            backupDir: $backupDir,
            status: UpdateJournalState::STATUS_IN_PROGRESS,
            completedSteps: [],
            currentStep: null,
            error: null,
            startedAt: $now,
            updatedAt: $now,
        );

        $this->save($state);

        return $state;
    }

    public function recordStepStarted(UpdateJournalState $state, string $step, int $now): UpdateJournalState
    {
        $next = new UpdateJournalState(
            updateId: $state->updateId,
            fromVersion: $state->fromVersion,
            targetVersion: $state->targetVersion,
            backupDir: $state->backupDir,
            status: UpdateJournalState::STATUS_IN_PROGRESS,
            completedSteps: $state->completedSteps,
            currentStep: $step,
            error: null,
            startedAt: $state->startedAt,
            updatedAt: $now,
        );

        $this->save($next);

        return $next;
    }

    public function recordStepCompleted(UpdateJournalState $state, string $step, int $now): UpdateJournalState
    {
        $completed = $state->completedSteps;
        if (!in_array($step, $completed, true)) {
            $completed[] = $step;
        }

        $next = new UpdateJournalState(
            updateId: $state->updateId,
            fromVersion: $state->fromVersion,
            targetVersion: $state->targetVersion,
            backupDir: $state->backupDir,
            status: UpdateJournalState::STATUS_IN_PROGRESS,
            completedSteps: $completed,
            currentStep: null,
            error: null,
            startedAt: $state->startedAt,
            updatedAt: $now,
        );

        $this->save($next);

        return $next;
    }

    public function markCompleted(UpdateJournalState $state, int $now): UpdateJournalState
    {
        $next = new UpdateJournalState(
            updateId: $state->updateId,
            fromVersion: $state->fromVersion,
            targetVersion: $state->targetVersion,
            backupDir: $state->backupDir,
            status: UpdateJournalState::STATUS_COMPLETED,
            completedSteps: $state->completedSteps,
            currentStep: null,
            error: null,
            startedAt: $state->startedAt,
            updatedAt: $now,
        );

        $this->save($next);

        return $next;
    }

    public function markRolledBack(UpdateJournalState $state, string $reason, int $now): UpdateJournalState
    {
        $next = new UpdateJournalState(
            updateId: $state->updateId,
            fromVersion: $state->fromVersion,
            targetVersion: $state->targetVersion,
            backupDir: $state->backupDir,
            status: UpdateJournalState::STATUS_ROLLED_BACK,
            completedSteps: $state->completedSteps,
            currentStep: null,
            error: $reason,
            startedAt: $state->startedAt,
            updatedAt: $now,
        );

        $this->save($next);

        return $next;
    }

    public function save(UpdateJournalState $state): void
    {
        $dir = dirname($this->journalFilePath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to create journal directory');
        }

        $tmp = $this->journalFilePath . '.tmp.' . bin2hex(random_bytes(6));
        $json = json_encode($state->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to write temp journal file');
        }

        @chmod($tmp, 0600);

        if (!rename($tmp, $this->journalFilePath)) {
            @unlink($tmp);
            throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to atomically replace journal file');
        }
    }
}
