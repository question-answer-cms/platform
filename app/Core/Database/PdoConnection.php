<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use QuestionAnswer\Contracts\Database\Connection;
use RuntimeException;

/**
 * A PDO-backed `Connection` that binds every value explicitly.
 *
 * Two things here are security controls rather than convenience:
 *
 * 1. **Bind, never interpolate.** Every parameter is bound with a `PDO::PARAM_*` type taken
 *    from the value, so a string containing quotes is data (SEC-C-01) and an integer is
 *    sent as an integer rather than as text the server has to coerce back.
 * 2. **Fail loudly.** A statement that does not prepare or execute throws instead of
 *    returning `false`, because a silently ignored write failure is how a half-applied
 *    change reaches production.
 *
 * The connection itself is created by the caller (or the container), which is where
 * `ATTR_EMULATE_PREPARES => false` and the UTC session timezone belong. This class does not
 * reconfigure a connection it was handed.
 */
final class PdoConnection implements Connection
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $rows = $this->statement($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
        $result = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $result[] = $row;
            }
        }

        return $result;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->statement($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->statement($sql, $params)->rowCount();
    }

    public function lastInsertId(): string
    {
        $id = $this->pdo->lastInsertId();

        return is_string($id) ? $id : '0';
    }

    /**
     * Run a statement that takes no parameters, such as DDL.
     *
     * Not every supported engine accepts `CREATE TABLE` through the prepared-statement
     * protocol, and there is nothing to bind in one, so this is the single path that bypasses
     * `prepare()`. It is not part of the `Connection` contract: schema migrations detect it
     * with `method_exists()` and fall back to `execute()` when a connection lacks it.
     */
    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /**
     * The parameters are typed as mixed on purpose: the public methods promise `scalar|null`,
     * and this guard is what turns a caller who ignores that promise into an exception
     * instead of a driver-level surprise halfway through execution.
     *
     * @param array<int|string, mixed> $params
     *
     * @throws RuntimeException When the statement cannot be prepared or executed.
     */
    private function statement(string $sql, array $params): PDOStatement
    {
        $prepared = $this->pdo->prepare($sql);

        if (!$prepared instanceof PDOStatement) {
            throw new RuntimeException(sprintf(
                'The database rejected the statement: %s',
                $this->pdo->errorInfo()[2] ?? 'unknown error'
            ));
        }

        $position = 0;

        foreach ($params as $name => $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException(
                    'Query parameters must be scalar or null; got ' . get_debug_type($value) . '.'
                );
            }

            $position++;
            $parameter = is_int($name)
                ? $position
                : (str_starts_with($name, ':') ? $name : ':' . $name);

            $prepared->bindValue($parameter, $value, self::parameterType($value));
        }

        if (!$prepared->execute()) {
            throw new RuntimeException(sprintf(
                'The statement failed: %s',
                $prepared->errorInfo()[2] ?? 'unknown error'
            ));
        }

        return $prepared;
    }

    private static function parameterType(mixed $value): int
    {
        return match (true) {
            $value === null => PDO::PARAM_NULL,
            is_bool($value) => PDO::PARAM_BOOL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        };
    }
}
