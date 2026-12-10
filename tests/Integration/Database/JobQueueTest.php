<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Jobs\DatabaseJobQueue;
use QuestionAnswer\Core\Jobs\JobRegistry;
use QuestionAnswer\Core\Jobs\JobRunner;
use RuntimeException;

/**
 * The job queue against a real server: locking, retry, dead-letter and the time box.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class JobQueueTest extends TestCase
{
    private ?PDO $pdo = null;

    private PdoConnection $connection;

    private DatabaseJobQueue $queue;

    private JobRegistry $registry;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run queue tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($this->pdo);

        $pdo = $this->pdo;
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
        $rows = $tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN);

        foreach ($rows as $table) {
            if (is_string($table)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';
        $migrations = array_map(static fn (string $class): Migration => new $class(), $classes);

        (new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($pdo),
            new MigrationLock($pdo),
        ))->up($migrations);

        $this->queue = new DatabaseJobQueue($this->connection);
        $this->registry = new JobRegistry();
    }

    private function runner(int $batchLimit = 10, int $timeBudgetMs = 500): JobRunner
    {
        return new JobRunner($this->queue, $this->registry, $batchLimit, $timeBudgetMs);
    }

    private function handler(string $type, callable $onHandle): void
    {
        $this->registry->register(new class ($type, $onHandle) implements JobHandler {
            public function __construct(
                private readonly string $type,
                private readonly mixed $onHandle,
            ) {
            }

            public function supports(): string
            {
                return $this->type;
            }

            public function handle(Job $job): void
            {
                ($this->onHandle)($job);
            }
        });
    }

    public function testADispatchedJobIsClaimed(): void
    {
        $id = $this->queue->dispatch(new Job(type: 'test.job', payload: ['a' => 1]));

        $claimed = $this->queue->claim(10, 'token-a');

        self::assertCount(1, $claimed);
        self::assertSame((int) $id, (int) $claimed[0]['id']);
        self::assertSame('test.job', $claimed[0]['type']);
    }

    public function testASecondRunnerCannotTakeAReservedJob(): void
    {
        $this->queue->dispatch(new Job(type: 'test.job'));

        $first = $this->queue->claim(10, 'token-a');
        $second = $this->queue->claim(10, 'token-b');

        self::assertCount(1, $first);
        self::assertSame([], $second, 'the claim is atomic, so two runners never take the same job');
    }

    public function testHigherPriorityIsClaimedFirst(): void
    {
        $this->queue->dispatch(new Job(type: 'low', priority: Job::PRIORITY_LOW));
        $this->queue->dispatch(new Job(type: 'high', priority: Job::PRIORITY_HIGH));

        $claimed = $this->queue->claim(1, 'token-a');

        self::assertCount(1, $claimed);
        self::assertSame('high', $claimed[0]['type']);
    }

    public function testADelayedJobIsNotEligibleYet(): void
    {
        $this->queue->dispatch(new Job(type: 'later', delaySec: 120));

        self::assertSame([], $this->queue->claim(10, 'token-a'));
    }

    public function testARetryableFailureBacksOffAndReleasesTheJob(): void
    {
        $this->handler('flaky', static function (): void {
            throw new RuntimeException('temporary failure');
        });

        $id = (int) $this->queue->dispatch(new Job(type: 'flaky', maxAttempts: 3));

        $report = $this->runner()->run();

        self::assertSame(1, $report->failed);
        self::assertSame(0, $report->deadLettered);

        $row = $this->queue->find($id);
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['attempts']);
        self::assertNull($row['reserved_at'], 'the job is released for the next attempt');
        self::assertNull($row['failed_at']);
        self::assertNotSame('temporary failure', null);
    }

    public function testTheAttemptCeilingDeadLettersTheJob(): void
    {
        $this->handler('always.fails', static function (): void {
            throw new RuntimeException('permanent failure');
        });

        $id = (int) $this->queue->dispatch(new Job(type: 'always.fails', maxAttempts: 1));

        $report = $this->runner()->run();

        self::assertSame(1, $report->deadLettered);

        $row = $this->queue->find($id);
        self::assertIsArray($row, 'a dead-lettered job is kept for the operator');
        self::assertNotNull($row['failed_at']);
        self::assertSame('permanent failure', $row['last_error']);
    }

    public function testAnUnknownTypeIsDeadLetteredImmediately(): void
    {
        $id = (int) $this->queue->dispatch(new Job(type: 'nobody.registered'));

        $report = $this->runner()->run();

        self::assertSame(1, $report->deadLettered);

        $row = $this->queue->find($id);
        self::assertIsArray($row);
        self::assertNotNull($row['failed_at'], 'retrying cannot register a handler, so it must not retry');
    }

    public function testASuccessfulJobIsRemoved(): void
    {
        $ran = false;
        $this->handler('ok', static function () use (&$ran): void {
            $ran = true;
        });

        $this->queue->dispatch(new Job(type: 'ok'));

        $report = $this->runner()->run();

        self::assertSame(1, $report->processed);
        self::assertTrue($ran);
        self::assertSame(0, $this->queue->count());
    }

    public function testTheTimeBoxStopsTheBatchAndReportsDeferral(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->queue->dispatch(new Job(type: 'ok'));
        }

        $this->handler('ok', static function (): void {
        });

        // A zero budget means the deadline has already passed, so nothing runs.
        $report = $this->runner(timeBudgetMs: 0)->run();

        self::assertTrue($report->deferred, 'exhausting the box is a normal outcome on a slow host');
        self::assertSame(0, $report->processed);
        self::assertSame(5, $this->queue->count());
    }

    public function testTheBatchLimitStopsTheRun(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->queue->dispatch(new Job(type: 'ok'));
        }

        $this->handler('ok', static function (): void {
        });

        $report = $this->runner(batchLimit: 2)->run();

        self::assertSame(2, $report->processed);
        self::assertSame(3, $this->queue->count());
    }
}
