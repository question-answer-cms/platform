<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Database\InMemoryQueryProfiler;
use QuestionAnswer\Core\Database\NPlusOneDetector;
use QuestionAnswer\Core\Database\QueryAssertions;
use QuestionAnswer\Core\Database\QueryBudget;
use QuestionAnswer\Core\Database\QueryBudgetViolation;

#[CoversClass(QueryBudget::class)]
#[CoversClass(QueryAssertions::class)]
#[CoversClass(NPlusOneDetector::class)]
#[CoversClass(QueryBudgetViolation::class)]
final class QueryBudgetTest extends TestCase
{
    private function profiler(int $queries, string $sql = 'SELECT id FROM questions WHERE slug = ?'): InMemoryQueryProfiler
    {
        $profiler = new InMemoryQueryProfiler();

        for ($i = 0; $i < $queries; $i++) {
            $profiler->record($sql, 0.5);
        }

        return $profiler;
    }

    private function budget(): QueryBudget
    {
        return new QueryBudget([
            'question.show' => 5,
            'question.index' => 2,
            'home' => 0,
        ]);
    }

    public function testAdeclaredBudgetIsReturned(): void
    {
        self::assertSame(5, $this->budget()->forRoute('question.show'));
    }

    public function testAnUndeclaredRouteFailsClosed(): void
    {
        $this->expectException(QueryBudgetViolation::class);

        $this->budget()->forRoute('new-page');
    }

    public function testEveryRouteMustDeclareABudget(): void
    {
        $this->budget()->assertAllDeclared(['question.show', 'question.index', 'home']);

        self::expectNotToPerformAssertions();
    }

    public function testAnUndeclaredRouteAmongDeclaredOnesFails(): void
    {
        $this->expectException(QueryBudgetViolation::class);
        $this->expectExceptionMessage('declares no query budget');

        $this->budget()->assertAllDeclared(['question.show', 'brand-new-page']);
    }

    public function testTheDeclaredRoutesAreListed(): void
    {
        self::assertSame(['home', 'question.index', 'question.show'], $this->budget()->routes());
    }
    public function testCachedRoutesAreTheZeroBudgets(): void
    {
        self::assertSame(['home'], QueryBudget::cachedRoutes(['home' => 0, 'question.show' => 5]));
    }

    public function testARequestWithinBudgetPasses(): void
    {
        $assertions = new QueryAssertions($this->budget());

        self::assertSame(3, $assertions->withinBudget($this->profiler(3), 'question.show'));
    }

    public function testAnOverrunFails(): void
    {
        $assertions = new QueryAssertions($this->budget());

        $this->expectException(QueryBudgetViolation::class);
        $this->expectExceptionMessage('Route "question.index" used 3 queries, over its budget of 2.');

        $assertions->withinBudget($this->profiler(3), 'question.index');
    }

    public function testACachedPathWithNoQueriesPasses(): void
    {
        (new QueryAssertions($this->budget()))->noQueries($this->profiler(0), 'home');

        self::expectNotToPerformAssertions();
    }

    public function testACachedPathThatQueriesFails(): void
    {
        $this->expectException(QueryBudgetViolation::class);
        $this->expectExceptionMessage('cached path must issue none');

        (new QueryAssertions($this->budget()))->noQueries($this->profiler(1), 'home');
    }

    public function testAPageWithoutNPlusOnePasses(): void
    {
        $profiler = new InMemoryQueryProfiler();
        $profiler->record('SELECT id FROM questions WHERE id = ?', 0.2);
        $profiler->record('SELECT id FROM answers WHERE question_id = ?', 0.2);
        $profiler->record('SELECT id FROM tags WHERE question_id = ?', 0.2);

        (new QueryAssertions($this->budget()))->noNPlusOne($profiler);

        self::expectNotToPerformAssertions();
    }

    public function testAnNPlusOneFails(): void
    {
        $profiler = new InMemoryQueryProfiler();

        for ($i = 1; $i <= 10; $i++) {
            $profiler->record('SELECT id FROM answers WHERE question_id = ' . $i, 0.2);
        }

        $this->expectException(QueryBudgetViolation::class);
        $this->expectExceptionMessage('Possible N+1');

        (new QueryAssertions($this->budget()))->noNPlusOne($profiler);
    }

    public function testLiteralsCollapseToTheSameShape(): void
    {
        $one = NPlusOneDetector::normalise("SELECT * FROM answers WHERE question_id = 1 AND title = 'hello'");
        $two = NPlusOneDetector::normalise("SELECT * FROM answers WHERE question_id = 2 AND title = 'world'");

        self::assertSame($one, $two);
    }

    public function testParameterListsCollapse(): void
    {
        self::assertSame(
            NPlusOneDetector::normalise('SELECT id FROM answers WHERE id IN (?, ?)'),
            NPlusOneDetector::normalise('SELECT id FROM answers WHERE id IN (?, ?, ?)')
        );
    }

    public function testAnIdentifierIsNotMistakenForANumber(): void
    {
        $shape = NPlusOneDetector::normalise('SELECT * FROM t WHERE collation = utf8mb4_bin');

        self::assertStringContainsString('utf8mb4_bin', $shape);
    }

    public function testNamedPlaceholdersCollapse(): void
    {
        self::assertSame(
            NPlusOneDetector::normalise('SELECT * FROM questions WHERE id = :question_id'),
            NPlusOneDetector::normalise('SELECT * FROM questions WHERE id = :other')
        );
    }

    public function testWhitespaceIsNormalised(): void
    {
        self::assertSame(
            NPlusOneDetector::normalise("SELECT *\n  FROM questions\tWHERE id = ?"),
            NPlusOneDetector::normalise('SELECT * FROM questions WHERE id = ?')
        );
    }

    public function testRepeatedShapesAreSortedByCount(): void
    {
        $profiler = new InMemoryQueryProfiler();

        for ($i = 0; $i < 2; $i++) {
            $profiler->record('SELECT id FROM tags WHERE id = ' . $i, 0.1);
            $profiler->record('SELECT id FROM tags WHERE id = ' . $i, 0.1);
        }

        for ($i = 0; $i < 5; $i++) {
            $profiler->record('SELECT id FROM answers WHERE id = ' . $i, 0.1);
        }

        $repeated = NPlusOneDetector::repeated($profiler, 2);

        self::assertCount(2, $repeated);
        self::assertSame(5, $repeated[0]['count']);
    }

    public function testTheThresholdIsConfigurable(): void
    {
        $profiler = $this->profiler(3);

        self::assertSame([], NPlusOneDetector::repeated($profiler, 4));
        self::assertCount(1, NPlusOneDetector::repeated($profiler, 3));
    }
}
