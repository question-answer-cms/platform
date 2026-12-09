<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\QueryProfiler;
use QuestionAnswer\Core\Database\InMemoryQueryProfiler;
use QuestionAnswer\Core\Database\ProfiledConnection;
use RuntimeException;

#[CoversClass(ProfiledConnection::class)]
#[CoversClass(InMemoryQueryProfiler::class)]
final class ProfiledConnectionTest extends TestCase
{
    private InMemoryQueryProfiler $profiler;

    protected function setUp(): void
    {
        $this->profiler = new InMemoryQueryProfiler();
    }

    private function profiled(FakeConnection $inner, bool $enabled = true): ProfiledConnection
    {
        return new ProfiledConnection($inner, $this->profiler, $enabled);
    }

    public function testEachStatementIsCounted(): void
    {
        $connection = $this->profiled(new FakeConnection());

        $connection->fetchAll('SELECT * FROM questions');
        $connection->fetchOne('SELECT * FROM questions WHERE id = ?', [1]);
        $connection->execute('UPDATE questions SET views = views + 1 WHERE id = ?', [1]);

        self::assertSame(3, $this->profiler->queryCount());
        self::assertCount(3, $this->profiler->entries());
    }

    public function testAReadIsCountedEvenWhenItReturnsNothing(): void
    {
        $connection = $this->profiled(new FakeConnection());

        self::assertNull($connection->fetchOne('SELECT * FROM questions WHERE id = ?', [99]));
        self::assertSame(1, $this->profiler->queryCount());
    }

    public function testInlineLiteralsAreReplacedInTheRecordedShape(): void
    {
        $this->profiled(new FakeConnection())->fetchAll(
            "SELECT * FROM questions WHERE title = 'how do I ask' AND votes > 30"
        );

        $entry = $this->profiler->entries()[0];

        self::assertSame("SELECT * FROM questions WHERE title = '?' AND votes > ?", $entry['sql']);
        self::assertStringNotContainsString('how do I ask', $entry['sql']);
        self::assertStringNotContainsString('30', $entry['sql']);
    }

    public function testBoundValuesNeverAppearInAnyRecord(): void
    {
        $secret = 'hunter2-not-in-the-log';

        $this->profiled(new FakeConnection())->fetchAll(
            'SELECT * FROM users WHERE password_hash = ? AND email = ?',
            [$secret, 'someone@example.com']
        );

        $recorded = json_encode($this->profiler->entries(), JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString($secret, $recorded);
        self::assertStringNotContainsString('someone@example.com', $recorded);
        self::assertStringContainsString('password_hash = ?', $recorded);
    }

    public function testProfilingIsOffByDefault(): void
    {
        $inner = new FakeConnection();
        $connection = new ProfiledConnection($inner, $this->profiler);

        $connection->fetchAll('SELECT * FROM questions');

        self::assertSame(0, $this->profiler->queryCount(), 'a diagnostic that is always on is a cost nobody measures');
        self::assertCount(1, $inner->calls, 'the query still ran');
    }

    public function testADisabledDecoratorStillForwardsEverything(): void
    {
        $inner = new FakeConnection([['id' => 1]], affected: 2, insertId: '7');
        $connection = new ProfiledConnection($inner, $this->profiler, false);

        self::assertSame([['id' => 1]], $connection->fetchAll('SELECT 1'));
        self::assertSame(2, $connection->execute('UPDATE x SET y = 1'));
        self::assertSame('7', $connection->lastInsertId());
        self::assertSame(0, $this->profiler->queryCount());
    }

    public function testABrokenProfilerNeverFailsTheQuery(): void
    {
        $broken = new class implements QueryProfiler {
            public function record(string $sql, float $durationMs): void
            {
                throw new RuntimeException('profiler is broken');
            }

            public function queryCount(): int
            {
                return 0;
            }

            public function totalDurationMs(): float
            {
                return 0.0;
            }

            public function entries(): array
            {
                return [];
            }

            public function reset(): void
            {
            }
        };

        $connection = new ProfiledConnection(new FakeConnection([['id' => 5]]), $broken, true);

        self::assertSame([['id' => 5]], $connection->fetchAll('SELECT * FROM questions'));
    }

    public function testDurationsAreRecordedAndSummed(): void
    {
        $connection = $this->profiled(new FakeConnection());

        $connection->fetchAll('SELECT 1');
        $connection->fetchAll('SELECT 2');

        $entries = $this->profiler->entries();

        self::assertGreaterThanOrEqual(0.0, $entries[0]['durationMs']);
        self::assertSame(
            $entries[0]['durationMs'] + $entries[1]['durationMs'],
            $this->profiler->totalDurationMs()
        );
    }

    public function testLastInsertIdIsNotCountedAsAQuery(): void
    {
        $connection = $this->profiled(new FakeConnection(insertId: '9'));

        self::assertSame('9', $connection->lastInsertId());
        self::assertSame(0, $this->profiler->queryCount());
    }

    public function testResetClearsTheCountAndDuration(): void
    {
        $connection = $this->profiled(new FakeConnection());
        $connection->fetchAll('SELECT 1');

        $this->profiler->reset();

        self::assertSame(0, $this->profiler->queryCount());
        self::assertSame(0.0, $this->profiler->totalDurationMs());
        self::assertSame([], $this->profiler->entries());
    }

    public function testPositionalAndNamedPlaceholdersSurviveTheShape(): void
    {
        $connection = $this->profiled(new FakeConnection());

        $connection->fetchAll('SELECT * FROM t WHERE a = ? AND b = :second', [1, 'second' => 2]);

        self::assertSame('SELECT * FROM t WHERE a = ? AND b = :second', $this->profiler->entries()[0]['sql']);
    }
}
