<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Database\MigrateCommand;
use QuestionAnswer\Core\Database\MigrationFailed;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationLocked;
use QuestionAnswer\Core\Database\MigrationReport;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Contracts\Database\Connection;
use RuntimeException;

#[CoversClass(MigrationRunner::class)]
#[CoversClass(MigrationLock::class)]
#[CoversClass(MigrateCommand::class)]
#[CoversClass(MigrationReport::class)]
#[CoversClass(MigrationFailed::class)]
#[CoversClass(MigrationLocked::class)]
final class MigrationRunnerTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private MigrationLock $lock;

    private MigrationRunner $runner;

    /**
     * @var list<string>
     */
    private array $log = [];

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->connection = new PdoConnection($this->pdo);
        $this->lock = new MigrationLock($this->pdo);
        $this->runner = new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($this->pdo),
            $this->lock,
        );
        $this->log = [];
    }

    private function migration(string $version, bool $reversible = true, string $label = 'test migration'): FakeMigration
    {
        return new FakeMigration(
            $version,
            $reversible,
            function (Connection $connection) use ($version): void {
                $this->log[] = 'up:' . $version;
            },
            function (Connection $connection) use ($version): void {
                $this->log[] = 'down:' . $version;
            },
            $label,
        );
    }

    public function testAppliesMigrationsInVersionOrderRegardlessOfInputOrder(): void
    {
        $report = $this->runner->up([
            $this->migration('2026_01_03'),
            $this->migration('2026_01_01'),
            $this->migration('2026_01_02'),
        ]);

        self::assertSame(['2026_01_01', '2026_01_02', '2026_01_03'], $report->applied);
        self::assertSame(['up:2026_01_01', 'up:2026_01_02', 'up:2026_01_03'], $this->log);
        self::assertSame(
            ['2026_01_01', '2026_01_02', '2026_01_03'],
            array_keys($this->runner->appliedVersions())
        );
    }

    public function testEachAppliedMigrationIsRecordedWithItsChecksum(): void
    {
        $this->runner->up([$this->migration('2026_01_01')]);

        $row = $this->connection->fetchOne('SELECT version, description, checksum, applied_at FROM schema_migrations WHERE version = ?', ['2026_01_01']);

        self::assertIsArray($row);
        self::assertSame('test migration', $row['description']);
        self::assertSame(64, strlen((string) $row['checksum']));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $row['applied_at']);
    }

    public function testReRunningSkipsAlreadyAppliedMigrations(): void
    {
        $migrations = [$this->migration('2026_01_01'), $this->migration('2026_01_02')];

        $first = $this->runner->up($migrations);
        $second = $this->runner->up($migrations);

        self::assertSame(['2026_01_01', '2026_01_02'], $first->applied);
        self::assertSame([], $second->applied);
        self::assertSame(['2026_01_01', '2026_01_02'], $second->skipped);
        self::assertSame(['up:2026_01_01', 'up:2026_01_02'], $this->log, 'each migration ran exactly once');
    }

    public function testAFailedMigrationStopsThePassAndNamesTheStep(): void
    {
        $failing = new FakeMigration('2026_01_02', true, static function (): void {
            throw new RuntimeException('column already exists');
        });

        try {
            $this->runner->up([$this->migration('2026_01_01'), $failing, $this->migration('2026_01_03')]);
            self::fail('a failing migration must stop the pass');
        } catch (MigrationFailed $failure) {
            self::assertSame('2026_01_02', $failure->step);
            self::assertStringContainsString('column already exists', $failure->getMessage());
        }

        self::assertSame(['2026_01_01'], array_keys($this->runner->appliedVersions()), 'the failed step is not recorded');
        self::assertSame(['up:2026_01_01'], $this->log, 'the pass stopped at the failing step');
        self::assertFalse($this->lock->isHeld(), 'the lock is released even when a migration fails');
    }

    public function testAMigrationEditedAfterItWasAppliedIsRefused(): void
    {
        $this->runner->up([$this->migration('2026_01_01', true, 'original description')]);

        $edited = $this->migration('2026_01_01', true, 'edited description');

        $this->expectException(MigrationFailed::class);
        $this->expectExceptionMessage('edited');

        $this->runner->up([$edited]);
    }

    public function testRollbackRunsOnlyReversibleMigrationsNewestFirst(): void
    {
        $this->runner->up([
            $this->migration('2026_01_01'),
            $this->migration('2026_01_02', false),
            $this->migration('2026_01_03'),
        ]);

        $this->log = [];
        $report = $this->runner->down([
            $this->migration('2026_01_01'),
            $this->migration('2026_01_02', false),
            $this->migration('2026_01_03'),
        ]);

        self::assertSame(['2026_01_03', '2026_01_01'], $report->applied, 'newest first, irreversible skipped');
        self::assertSame(['2026_01_02'], $report->irreversibleSkipped);
        self::assertSame(['down:2026_01_03', 'down:2026_01_01'], $this->log);
        self::assertSame(['2026_01_02'], array_keys($this->runner->appliedVersions()));
    }

    public function testAHeldLockStopsASecondRunner(): void
    {
        self::assertTrue($this->lock->acquire());

        try {
            $this->expectException(MigrationLocked::class);

            $this->runner->up([$this->migration('2026_01_01')]);
        } finally {
            $this->lock->release();
        }
    }

    public function testTheLockIsFreeAfterAPass(): void
    {
        $this->runner->up([$this->migration('2026_01_01')]);

        self::assertFalse($this->lock->isHeld());
        self::assertTrue($this->lock->acquire());
        $this->lock->release();
    }

    public function testTheCommandReportsAppliedStepsAndSucceeds(): void
    {
        $lines = [];
        $command = new MigrateCommand(
            $this->runner,
            [$this->migration('2026_01_01')],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        self::assertSame(0, $command->run());
        self::assertSame(['Applied 2026_01_01'], $lines);
    }

    public function testTheCommandReportsNothingToMigrate(): void
    {
        $lines = [];
        $command = new MigrateCommand($this->runner, [], static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(0, $command->run());
        self::assertSame(['Nothing to migrate.'], $lines);
    }

    public function testTheCommandReturnsOneWhenAMigrationFails(): void
    {
        $failing = new FakeMigration('2026_01_01', true, static function (): void {
            throw new RuntimeException('boom');
        });

        $lines = [];
        $command = new MigrateCommand($this->runner, [$failing], static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(1, $command->run());
        self::assertStringContainsString('2026_01_01', $lines[0] ?? '');
    }

    public function testTheCommandReturnsTwoWhenAnotherProcessHoldsTheLock(): void
    {
        self::assertTrue($this->lock->acquire());

        try {
            $lines = [];
            $command = new MigrateCommand($this->runner, [$this->migration('2026_01_01')], static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

            self::assertSame(2, $command->run());
            self::assertStringContainsString('already running', $lines[0] ?? '');
        } finally {
            $this->lock->release();
        }
    }
}
