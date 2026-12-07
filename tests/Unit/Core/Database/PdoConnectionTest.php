<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Database\PdoConnection;

#[CoversClass(PdoConnection::class)]
final class PdoConnectionTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        // No declared type, so SQLite keeps the bound value's own type instead of coercing it.
        $this->pdo->exec('CREATE TABLE raw (v)');

        $this->connection = new PdoConnection($this->pdo);
    }

    public function testExecuteReturnsTheAffectedRowCount(): void
    {
        $affected = $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['first']);

        self::assertSame(1, $affected);
    }

    public function testLastInsertIdIsReturnedAsAString(): void
    {
        $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['first']);

        self::assertSame('1', $this->connection->lastInsertId());
    }

    public function testFetchAllReturnsEveryRow(): void
    {
        $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['a']);
        $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['b']);

        self::assertSame([['name' => 'a'], ['name' => 'b']], $this->connection->fetchAll('SELECT name FROM t ORDER BY id'));
    }

    public function testFetchAllReturnsAnEmptyList(): void
    {
        self::assertSame([], $this->connection->fetchAll('SELECT name FROM t'));
    }

    public function testFetchOneReturnsNullWhenNoRowMatches(): void
    {
        self::assertNull($this->connection->fetchOne('SELECT name FROM t WHERE id = ?', [99]));
    }

    public function testFetchOneReturnsTheFirstRow(): void
    {
        $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['only']);

        self::assertSame(['name' => 'only'], $this->connection->fetchOne('SELECT name FROM t'));
    }

    public function testPositionalParametersAreBound(): void
    {
        $this->connection->execute('INSERT INTO t (name) VALUES (?)', ['bound']);

        self::assertSame('bound', $this->connection->fetchOne('SELECT name FROM t WHERE name = ?', ['bound'])['name'] ?? null);
    }

    public function testNamedParametersAreBoundWithOrWithoutTheColon(): void
    {
        $this->connection->execute('INSERT INTO t (name) VALUES (:name)', ['name' => 'named']);
        $this->connection->execute('INSERT INTO t (name) VALUES (:name)', [':name' => 'prefixed']);

        self::assertSame(2, count($this->connection->fetchAll('SELECT name FROM t')));
    }

    public function testAnInjectionPayloadIsStoredAsData(): void
    {
        $payload = "Robert'); DROP TABLE t;--";

        $this->connection->execute('INSERT INTO t (name) VALUES (?)', [$payload]);

        $row = $this->connection->fetchOne('SELECT name FROM t WHERE name = ?', [$payload]);

        self::assertSame($payload, $row['name'] ?? null, 'the payload is a value, not SQL');
        self::assertCount(1, $this->connection->fetchAll('SELECT name FROM t'), 'the table still exists and holds one row');
    }

    public function testAnIntegerParameterKeepsItsType(): void
    {
        $this->connection->execute('INSERT INTO raw (v) VALUES (?)', [42]);

        self::assertSame('integer', $this->connection->fetchOne('SELECT typeof(v) AS t FROM raw')['t'] ?? null);
    }

    public function testANullParameterKeepsItsNullType(): void
    {
        $this->connection->execute('INSERT INTO raw (v) VALUES (?)', [null]);

        self::assertSame('null', $this->connection->fetchOne('SELECT typeof(v) AS t FROM raw')['t'] ?? null);
    }

    public function testANonScalarParameterIsRejectedBeforeItReachesTheDriver(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // Deliberately violates the declared parameter type, because that is the caller this
        // guard exists for; the type system is what we are testing past.
        // @phpstan-ignore argument.type
        $this->connection->execute('INSERT INTO t (name) VALUES (?)', [['nested']]);
    }

    public function testABrokenStatementThrowsRatherThanReturningFalse(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->connection->fetchAll('SELECT * FROM table_that_does_not_exist');
    }
}
