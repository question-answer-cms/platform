<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Installer\MaintenanceLock;
use QuestionAnswer\Modules\Installer\UpdateJournal;
use QuestionAnswer\Modules\Installer\UpdateJournalState;
use QuestionAnswer\Modules\Installer\UpdateLockException;
use QuestionAnswer\Modules\Installer\UpdateStepCoordinator;
use RuntimeException;
use Throwable;

/**
 * Positive and fail-closed negative tests for the exclusive maintenance lock and
 * crash-resumable update journal (UPD-004).
 */
final class MaintenanceLockAndJournalTest extends TestCase
{
    private string $tempDir;
    private string $lockPath;
    private string $journalPath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_upd_journal_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
        $this->lockPath = $this->tempDir . DIRECTORY_SEPARATOR . 'maintenance.lock';
        $this->journalPath = $this->tempDir . DIRECTORY_SEPARATOR . 'update-journal.json';
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testStopAfterEveryStepAndResumeExecutesEachStepExactlyOnce(): void
    {
        $now = 1_800_000_000;
        $executed = [];

        $handlers = [];
        foreach (UpdateJournalState::ORDERED_STEPS as $step) {
            $handlers[$step] = static function () use (&$executed, $step): void {
                $executed[] = $step;
            };
        }

        $initialCoordinator = new UpdateStepCoordinator(
            new MaintenanceLock($this->lockPath),
            new UpdateJournal($this->journalPath),
        );

        $started = $initialCoordinator->start('upd-001', '0.4.0', '0.5.0', '/private/backups/upd-001', $now);
        $lockToken = $started['lockToken'];

        $totalSteps = count(UpdateJournalState::ORDERED_STEPS);
        $lastState = $started['state'];

        // Simulate stopping the PHP process after EVERY step by creating fresh instances each iteration
        for ($i = 0; $i < $totalSteps; $i++) {
            $freshLock = new MaintenanceLock($this->lockPath);
            self::assertTrue($freshLock->isActive($now + $i));

            $freshCoordinator = new UpdateStepCoordinator($freshLock, new UpdateJournal($this->journalPath));
            $lastState = $freshCoordinator->advanceOneStep(
                $lockToken,
                $handlers,
                static function (): void {
                    self::fail('Rollback should not fire during healthy step-by-step resume.');
                },
                $now + $i + 1,
            );

            if ($i < $totalSteps - 1) {
                self::assertSame(UpdateJournalState::STATUS_IN_PROGRESS, $lastState->status);
                self::assertCount($i + 1, $lastState->completedSteps);
            }
        }

        self::assertSame(UpdateJournalState::STATUS_COMPLETED, $lastState->status);
        self::assertSame(UpdateJournalState::ORDERED_STEPS, $executed);
        self::assertFalse((new MaintenanceLock($this->lockPath))->isActive($now + 100));
    }

    public function testFailureMidUpdateTriggersRollbackMarksJournalAndReleasesLock(): void
    {
        $now = 1_800_000_000;
        $coordinator = new UpdateStepCoordinator(
            new MaintenanceLock($this->lockPath),
            new UpdateJournal($this->journalPath),
        );

        $started = $coordinator->start('upd-fail', '0.4.0', '0.5.0', '/private/backups/upd-fail', $now);
        $lockToken = $started['lockToken'];

        $rolledBackStep = null;
        $handlers = [
            UpdateJournalState::STEP_VERIFY_METADATA => static function (): void {
            },
            UpdateJournalState::STEP_STAGE_ARCHIVE => static function (): void {
                throw new RuntimeException('Disk full while staging archive');
            },
        ];

        $onRollback = static function (UpdateJournalState $state, Throwable $e) use (&$rolledBackStep): void {
            $rolledBackStep = $state->currentStep . ':' . $e->getMessage();
        };

        $step1 = $coordinator->advanceOneStep($lockToken, $handlers, $onRollback, $now + 1);
        self::assertSame(UpdateJournalState::STATUS_IN_PROGRESS, $step1->status);

        $step2 = $coordinator->advanceOneStep($lockToken, $handlers, $onRollback, $now + 2);
        self::assertSame(UpdateJournalState::STATUS_ROLLED_BACK, $step2->status);
        self::assertSame('stage_archive:Disk full while staging archive', $rolledBackStep);
        self::assertSame('Disk full while staging archive', $step2->error);
        self::assertFalse((new MaintenanceLock($this->lockPath))->isActive($now + 3));
    }

    public function testFailClosedEnforcesExclusiveLockAndStaleLockReclamation(): void
    {
        $now = 1_800_000_000;
        $lock = new MaintenanceLock($this->lockPath);

        $token1 = $lock->acquire('upd-1', $now, ttlSeconds: 600);
        self::assertTrue($lock->isActive($now + 10));
        self::assertSame('upd-1', $lock->status()['updateId'] ?? null);

        // Concurrent second update must fail closed
        try {
            $lock->acquire('upd-2', $now + 10, ttlSeconds: 600);
            self::fail('Second concurrent update must be refused.');
        } catch (UpdateLockException $e) {
            self::assertSame(UpdateLockException::REASON_ALREADY_LOCKED, $e->reasonCode);
        }

        // Wrong token cannot release lock
        try {
            $lock->release('wrong-token');
            self::fail('Wrong lock token must be refused.');
        } catch (UpdateLockException $e) {
            self::assertSame(UpdateLockException::REASON_INVALID_TOKEN, $e->reasonCode);
        }

        // Once stale (past TTL), a new updater can safely reclaim the lock
        $token2 = $lock->acquire('upd-2', $now + 601, ttlSeconds: 600);
        self::assertNotSame($token1, $token2);
        $statusAfterReclaim = (new MaintenanceLock($this->lockPath))->status();
        self::assertIsArray($statusAfterReclaim);
        self::assertSame('upd-2', $statusAfterReclaim['updateId']);

        $lock->release($token2);
        self::assertFalse($lock->isActive($now + 602));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
