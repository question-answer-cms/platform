<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable persisted journal state recording each completed update step for crash recovery (UPD-004).
 */
final readonly class UpdateJournalState
{
    public const STEP_VERIFY_METADATA = 'verify_metadata';
    public const STEP_STAGE_ARCHIVE = 'stage_archive';
    public const STEP_CREATE_BACKUP = 'create_backup';
    public const STEP_APPLY_FILES = 'apply_files';
    public const STEP_RUN_MIGRATIONS = 'run_migrations';
    public const STEP_VERIFY_HEALTH = 'verify_health';

    /** @var list<string> */
    public const ORDERED_STEPS = [
        self::STEP_VERIFY_METADATA,
        self::STEP_STAGE_ARCHIVE,
        self::STEP_CREATE_BACKUP,
        self::STEP_APPLY_FILES,
        self::STEP_RUN_MIGRATIONS,
        self::STEP_VERIFY_HEALTH,
    ];

    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ROLLED_BACK = 'rolled_back';
    public const STATUS_FAILED = 'failed';

    /**
     * @param list<string> $completedSteps
     */
    public function __construct(
        public string $updateId,
        public string $fromVersion,
        public string $targetVersion,
        public string $backupDir,
        public string $status,
        public array $completedSteps,
        public ?string $currentStep,
        public ?string $error,
        public int $startedAt,
        public int $updatedAt,
    ) {
    }

    public function nextPendingStep(): ?string
    {
        foreach (self::ORDERED_STEPS as $step) {
            if (!in_array($step, $this->completedSteps, true)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'updateId' => $this->updateId,
            'fromVersion' => $this->fromVersion,
            'targetVersion' => $this->targetVersion,
            'backupDir' => $this->backupDir,
            'status' => $this->status,
            'completedSteps' => $this->completedSteps,
            'currentStep' => $this->currentStep,
            'error' => $this->error,
            'startedAt' => $this->startedAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $completed = [];
        if (is_array($data['completedSteps'] ?? null)) {
            foreach ($data['completedSteps'] as $step) {
                if (is_string($step) && in_array($step, self::ORDERED_STEPS, true)) {
                    $completed[] = $step;
                }
            }
        }

        return new self(
            updateId: is_string($data['updateId'] ?? null) ? $data['updateId'] : '',
            fromVersion: is_string($data['fromVersion'] ?? null) ? $data['fromVersion'] : '',
            targetVersion: is_string($data['targetVersion'] ?? null) ? $data['targetVersion'] : '',
            backupDir: is_string($data['backupDir'] ?? null) ? $data['backupDir'] : '',
            status: is_string($data['status'] ?? null) ? $data['status'] : self::STATUS_FAILED,
            completedSteps: $completed,
            currentStep: is_string($data['currentStep'] ?? null) ? $data['currentStep'] : null,
            error: is_string($data['error'] ?? null) ? $data['error'] : null,
            startedAt: is_int($data['startedAt'] ?? null) ? $data['startedAt'] : 0,
            updatedAt: is_int($data['updatedAt'] ?? null) ? $data['updatedAt'] : 0,
        );
    }
}
