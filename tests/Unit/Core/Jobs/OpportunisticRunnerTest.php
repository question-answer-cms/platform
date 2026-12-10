<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Jobs;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Jobs\JobRunReport;
use QuestionAnswer\Core\Jobs\OpportunisticRunner;

#[CoversClass(OpportunisticRunner::class)]
#[CoversClass(JobRunReport::class)]
final class OpportunisticRunnerTest extends TestCase
{
    public function testTheBatchRunsOnlyAfterTheResponseIsFlushed(): void
    {
        $order = [];

        $runner = new OpportunisticRunner(
            static function (?int $limit = null, ?int $budget = null) use (&$order): JobRunReport {
                $order[] = 'work';

                return new JobRunReport(processed: 1);
            },
            static function () use (&$order): void {
                $order[] = 'flush';
            },
        );

        $report = $runner->afterResponse();

        self::assertSame(['flush', 'work'], $order, 'the visitor must have their bytes before the work starts');
        self::assertInstanceOf(JobRunReport::class, $report);
        self::assertSame(1, $report->processed);
    }

    public function testWithoutFinishRequestSupportTheBatchIsDeferred(): void
    {
        $ran = false;

        $runner = new OpportunisticRunner(
            static function () use (&$ran): JobRunReport {
                $ran = true;

                return new JobRunReport();
            },
            null,
        );

        // In the CLI SAPI neither fastcgi_finish_request nor litespeed_finish_request exists,
        // which is exactly the "cannot flush" case the runner must treat as "do nothing".
        self::assertNull($runner->afterResponse());
        self::assertFalse($ran, 'work must not run inline when the response cannot be flushed first');
    }

    public function testTheBoundsArePassedThrough(): void
    {
        $received = [];

        $runner = new OpportunisticRunner(
            static function (?int $limit = null, ?int $budget = null) use (&$received): JobRunReport {
                $received = [$limit, $budget];

                return new JobRunReport();
            },
            static function (): void {
            },
        );

        $runner->afterResponse(3, 250);

        self::assertSame([3, 250], $received);
    }

    public function testReportCountsAddUp(): void
    {
        $report = new JobRunReport(processed: 4, failed: 1, deadLettered: 2, deferred: true);

        self::assertSame(7, $report->touched());
        self::assertTrue($report->deferred);
    }
}
