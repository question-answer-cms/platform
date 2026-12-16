<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Modules\Search\SearchIndexSync;
use QuestionAnswer\Modules\Search\SearchRejected;
use RuntimeException;

#[CoversClass(SearchIndexSync::class)]
final class SearchIndexSyncTest extends TestCase
{
    public function testPublishUpdatesNodeInSameTransactionAndInvalidatesSearchTags(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $jobId = $sync->publish('101', 'Install PHP 8.5', 'Use shared hosting.', 'en');

        self::assertNull($jobId);
        self::assertSame(1, $txCount);
        self::assertCount(1, $executed);
        self::assertStringContainsString("status = 'published'", $executed[0]['sql']);
        self::assertStringContainsString("visibility = 'public'", $executed[0]['sql']);
        self::assertSame(['Install PHP 8.5', 'Use shared hosting.', '101'], $executed[0]['params']);
        self::assertSame(
            [['search:results', 'search:locale:en', 'search:node:101']],
            $invalidatedTags
        );
        self::assertCount(1, $changes);
        self::assertFalse($changes[0]->becameNonPublic);
        self::assertSame([], $dispatched);
    }

    public function testEditUpdatesNodeSynchronouslyInTransaction(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $sync->edit('101', 'Updated title', 'Updated body text', 'de');

        self::assertSame(1, $txCount);
        self::assertCount(1, $executed);
        self::assertSame(['Updated title', 'Updated body text', '101'], $executed[0]['params']);
        self::assertSame(
            [['search:results', 'search:locale:de', 'search:node:101']],
            $invalidatedTags
        );
        self::assertCount(1, $changes);
        self::assertFalse($changes[0]->becameNonPublic);
    }

    public function testAsyncEditEnqueuesBoundedJobWithinOneMinuteAndHandlerAppliesIt(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $jobId = $sync->edit('202', null, 'Revised answer body', 'en', asyncReindex: true, delaySec: 15);

        self::assertSame('job-1', $jobId);
        self::assertSame(0, $txCount, 'async path defers DB update to the job handler');
        self::assertCount(1, $dispatched);
        self::assertSame(SearchIndexSync::JOB_TYPE, $dispatched[0]->type);
        self::assertSame(15, $dispatched[0]->delaySec);
        self::assertSame(Job::PRIORITY_HIGH, $dispatched[0]->priority);

        $sync->handle($dispatched[0]);

        self::assertSame(1, $txCount);
        self::assertCount(1, $executed);
        self::assertSame(['Revised answer body', '202'], $executed[0]['params']);
        self::assertSame(
            [['search:results', 'search:locale:en', 'search:node:202']],
            $invalidatedTags
        );
    }

    public function testAsyncDelayExceedingOneMinuteIsRefused(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $this->expectException(SearchRejected::class);

        $sync->publish('101', 'Title', 'Body', 'en', asyncReindex: true, delaySec: 61);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hideReasons(): iterable
    {
        yield 'moderated' => ['moderated', "status = 'moderated'"];
        yield 'private' => ['private', "visibility = 'private'"];
        yield 'unlisted' => ['unlisted', "visibility = 'unlisted'"];
        yield 'deleted' => ['deleted', 'deleted_at = NOW(6)'];
    }

    #[DataProvider('hideReasons')]
    public function testHideAlwaysRunsSynchronouslyAndMarksBecameNonPublic(
        string $reason,
        string $expectedSqlFragment,
    ): void {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $sync->hide('303', 'en', $reason);

        self::assertSame(1, $txCount);
        self::assertSame([], $dispatched, 'hiding must never be deferred to a background job (SEC-D-04)');
        self::assertCount(1, $executed);
        self::assertStringContainsString($expectedSqlFragment, $executed[0]['sql']);
        self::assertSame(['303'], $executed[0]['params']);
        self::assertSame(
            [['search:results', 'search:locale:en', 'search:node:303']],
            $invalidatedTags
        );
        self::assertCount(1, $changes);
        self::assertTrue($changes[0]->becameNonPublic);
    }

    public function testHideRejectsUnknownReasonFailClosed(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $this->expectException(SearchRejected::class);

        $sync->hide('303', 'en', 'archived-invalid');
    }

    public function testRejectsEmptyNodeIdOrInvalidLocale(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        $this->expectException(SearchRejected::class);

        $sync->publish('   ', 'Title', 'Body', 'en');
    }

    public function testJobHandlerRejectsMalformedPayload(): void
    {
        $executed = [];
        $txCount = 0;
        $invalidatedTags = [];
        $changes = [];
        $dispatched = [];

        $sync = $this->makeSync($executed, $txCount, $invalidatedTags, $changes, $dispatched);

        self::assertSame(SearchIndexSync::JOB_TYPE, $sync->supports());

        $this->expectException(RuntimeException::class);

        $sync->handle(new Job(SearchIndexSync::JOB_TYPE, ['action' => 'hide', 'nodeId' => '1']));
    }

    /**
     * @param list<array{sql: string, params: array<int|string, mixed>}> $executed
     * @param list<list<string>>                                         $invalidatedTags
     * @param list<ResourceChange>                                       $changes
     * @param list<Job>                                                  $dispatched
     */
    private function makeSync(
        array &$executed,
        int &$txCount,
        array &$invalidatedTags,
        array &$changes,
        array &$dispatched,
    ): SearchIndexSync {
        $connection = new class ($executed) implements Connection {
            /** @var list<array{sql: string, params: array<int|string, mixed>}> */
            private array $executed;

            /**
             * @param list<array{sql: string, params: array<int|string, mixed>}> $executed
             */
            public function __construct(array &$executed)
            {
                $this->executed = &$executed;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function execute(string $sql, array $params = []): int
            {
                $this->executed[] = ['sql' => $sql, 'params' => $params];

                return 1;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };

        $transactions = new class ($txCount) implements TransactionManager {
            private int $txCount;

            public function __construct(int &$txCount)
            {
                $this->txCount = &$txCount;
            }

            public function run(callable $callback): mixed
            {
                $this->txCount++;

                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };

        $cache = new class ($invalidatedTags) implements TaggedCache {
            /** @var list<list<string>> */
            private array $invalidatedTags;

            /**
             * @param list<list<string>> $invalidatedTags
             */
            public function __construct(array &$invalidatedTags)
            {
                $this->invalidatedTags = &$invalidatedTags;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }

            public function set(string $key, mixed $value, ?int $ttlSeconds = null): bool
            {
                return true;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function has(string $key): bool
            {
                return false;
            }

            public function setWithTags(
                string $key,
                mixed $value,
                int $ttlSeconds,
                array $tags,
                int $staleSeconds = 0,
            ): bool {
                return true;
            }

            public function invalidateTags(array $tags): void
            {
                $this->invalidatedTags[] = $tags;
            }
        };

        $bus = new class ($changes) implements InvalidationBus {
            /** @var list<ResourceChange> */
            private array $changes;

            /**
             * @param list<ResourceChange> $changes
             */
            public function __construct(array &$changes)
            {
                $this->changes = &$changes;
            }

            public function publish(ResourceChange $change): void
            {
                $this->changes[] = $change;
            }
        };

        $jobs = new class ($dispatched) implements JobDispatcher {
            /** @var list<Job> */
            private array $dispatched;

            /**
             * @param list<Job> $dispatched
             */
            public function __construct(array &$dispatched)
            {
                $this->dispatched = &$dispatched;
            }

            public function dispatch(Job $job): string
            {
                $this->dispatched[] = $job;

                return 'job-' . count($this->dispatched);
            }
        };

        return new SearchIndexSync($connection, $transactions, $cache, $bus, $jobs);
    }
}
