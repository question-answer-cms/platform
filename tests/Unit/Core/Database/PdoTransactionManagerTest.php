<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use RuntimeException;

#[CoversClass(PdoTransactionManager::class)]
final class PdoTransactionManagerTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private PdoTransactionManager $transactions;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');

        $this->connection = new PdoConnection($this->pdo);
        $this->transactions = new PdoTransactionManager($this->pdo);
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return array_column($this->connection->fetchAll('SELECT name FROM t ORDER BY id'), 'name');
    }

    public function testASuccessfulBlockCommits(): void
    {
        $this->transactions->run(function (): void {
            $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['committed']);
        });

        self::assertSame(['committed'], $this->names());
    }

    public function testAFailingBlockRollsBackAndRethrows(): void
    {
        $caught = null;

        try {
            $this->transactions->run(function (): void {
                $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['rolled back']);
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(RuntimeException::class, $caught);
        self::assertSame('boom', $caught->getMessage());
        self::assertSame([], $this->names(), 'the write inside the failed block is gone');
    }

    public function testTheCallbackResultIsReturned(): void
    {
        $result = $this->transactions->run(fn (): string => 'value');

        self::assertSame('value', $result);
    }

    public function testNestingReportsItsLevelAndReturnsToZero(): void
    {
        $levels = [];

        $this->transactions->run(function () use (&$levels): void {
            $levels[] = $this->transactions->nestingLevel();

            $this->transactions->run(function () use (&$levels): void {
                $levels[] = $this->transactions->nestingLevel();
            });

            $levels[] = $this->transactions->nestingLevel();
        });

        self::assertSame([1, 2, 1], $levels);
        self::assertSame(0, $this->transactions->nestingLevel());
    }

    public function testAFailedInnerBlockRollsBackOnlyItsOwnWork(): void
    {
        $this->transactions->run(function (): void {
            $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['outer before']);

            try {
                $this->transactions->run(function (): void {
                    $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['inner']);
                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException) {
                // The outer unit of work recovers and continues.
            }

            $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['outer after']);
        });

        self::assertSame(['outer before', 'outer after'], $this->names(), 'the savepoint confined the rollback');
    }

    public function testAFailedInnerBlockThatEscapesRollsBackEverything(): void
    {
        $message = null;

        try {
            $this->transactions->run(function (): void {
                $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['outer']);

                $this->transactions->run(function (): void {
                    $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['inner']);
                    throw new RuntimeException('inner failure');
                });
            });
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        self::assertSame('inner failure', $message, 'the exception must propagate');
        self::assertSame([], $this->names(), 'an escaping failure takes the outer block with it');
        self::assertSame(0, $this->transactions->nestingLevel());
    }

    public function testANestedSuccessReleasesItsSavepointAndCommitsOnce(): void
    {
        $this->transactions->run(function (): void {
            $this->transactions->run(function (): void {
                $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['inner']);
            });
            $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['outer']);
        });

        self::assertSame(['inner', 'outer'], $this->names());
        self::assertFalse($this->pdo->inTransaction(), 'the outer block committed exactly once');
    }
}
