<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Database\SqlShape;

#[CoversClass(SqlShape::class)]
final class SqlShapeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statements(): iterable
    {
        yield 'single-quoted literal' => [
            "SELECT * FROM t WHERE name = 'bob'",
            "SELECT * FROM t WHERE name = '?'",
        ];

        yield 'escaped quote inside a literal' => [
            "SELECT * FROM t WHERE name = 'it''s'",
            "SELECT * FROM t WHERE name = '?'",
        ];

        yield 'double-quoted literal' => [
            'SELECT * FROM t WHERE name = "bob"',
            'SELECT * FROM t WHERE name = "?"',
        ];

        yield 'integer literal' => [
            'SELECT * FROM t WHERE id = 42',
            'SELECT * FROM t WHERE id = ?',
        ];

        yield 'decimal literal' => [
            'SELECT * FROM t WHERE score > 4.25',
            'SELECT * FROM t WHERE score > ?',
        ];

        yield 'hex literal' => [
            'SELECT * FROM t WHERE token = 0xDEADBEEF',
            'SELECT * FROM t WHERE token = ?',
        ];

        yield 'identifier with a digit keeps its name' => [
            'SELECT col1 FROM t2 WHERE col3 = 1',
            'SELECT col1 FROM t2 WHERE col3 = ?',
        ];

        yield 'placeholders survive' => [
            'SELECT * FROM t WHERE a = ? AND b = :second',
            'SELECT * FROM t WHERE a = ? AND b = :second',
        ];

        yield 'whitespace is collapsed' => [
            "SELECT *\n  FROM t\n\tWHERE id = 7",
            'SELECT * FROM t WHERE id = ?',
        ];
    }

    #[DataProvider('statements')]
    public function testNormalisesToAShape(string $sql, string $expected): void
    {
        self::assertSame($expected, SqlShape::normalize($sql));
    }

    public function testAPayloadCannotSurviveNormalisation(): void
    {
        $shape = SqlShape::normalize("SELECT * FROM users WHERE name = 'Robert''); DROP TABLE users;--'");

        self::assertStringNotContainsString('Robert', $shape);
        self::assertStringNotContainsString('DROP TABLE', $shape);
    }

    public function testTheSameStatementWithDifferentValuesHasOneShape(): void
    {
        $first = SqlShape::normalize("SELECT * FROM t WHERE name = 'alice' AND id = 1");
        $second = SqlShape::normalize("SELECT * FROM t WHERE name = 'bob' AND id = 999");

        self::assertSame($first, $second, 'this is what makes counting by shape possible');
    }
}
