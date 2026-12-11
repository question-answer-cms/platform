<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Security\DatabaseRateLimiter;

/**
 * The database limiter against a real server: atomic counter, shared state, window rollover.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class DatabaseRateLimiterTest extends TestCase
{
    private PDO $pdo;

    private DatabaseRateLimiter $limiter;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run limiter tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $connection = new PdoConnection($this->pdo);

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');

        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (is_string($table)) {
                $this->pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        (new MigrationRunner(
            $connection,
            new PdoTransactionManager($this->pdo),
            new MigrationLock($this->pdo),
        ))->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->limiter = new DatabaseRateLimiter($connection);
    }

    public function testTheSchemaHasTheRateLimitTable(): void
    {
        $exists = $this->pdo->query("SHOW TABLES LIKE 'rate_limits'");

        self::assertNotFalse($exists);
        self::assertNotSame([], $exists->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testHitsAreAllowedUpToTheLimit(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $result = $this->limiter->hit('login:account:alice', 3, 60);

            self::assertTrue($result['allowed'], 'hit ' . $i);
        }

        self::assertFalse($this->limiter->hit('login:account:alice', 3, 60)['allowed']);
    }

    public function testABurstPastTheLimitIsRefusedButEveryHitIsCounted(): void
    {
        $allowed = 0;

        for ($i = 0; $i < 10; $i++) {
            if ($this->limiter->hit('burst', 5, 60)['allowed']) {
                $allowed++;
            }
        }

        self::assertSame(5, $allowed, 'exactly the limit is allowed');
        self::assertSame(10, $this->attempts('burst'), 'every attempt is counted, including refused ones');
    }

    public function testTheCounterIsSharedAcrossInstances(): void
    {
        $other = new DatabaseRateLimiter(new PdoConnection($this->pdo));

        for ($i = 0; $i < 3; $i++) {
            $this->limiter->hit('shared', 3, 60);
        }

        self::assertFalse($other->hit('shared', 3, 60)['allowed'], 'a limiter in another worker must see the same counter');
    }

    public function testResetClearsTheCounter(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->limiter->hit('reset-me', 3, 60);
        }

        $this->limiter->reset('reset-me');

        self::assertSame(0, $this->attempts('reset-me'));
        self::assertTrue($this->limiter->hit('reset-me', 3, 60)['allowed']);
    }

    public function testTheKeysAreStoredHashed(): void
    {
        $this->limiter->hit('login:account:alice@example.com', 5, 60);

        $statement = $this->pdo->query('SELECT limiter_key FROM rate_limits');
        self::assertNotFalse($statement);

        $stored = $statement->fetchAll(PDO::FETCH_COLUMN);

        self::assertCount(1, $stored);
        self::assertStringNotContainsString('alice', (string) $stored[0], 'the address must not be stored in plaintext');
        self::assertSame(64, strlen((string) $stored[0]));
    }

    public function testANewWindowAllowsAgain(): void
    {
        self::assertTrue($this->limiter->hit('window', 1, 1)['allowed']);
        self::assertFalse($this->limiter->hit('window', 1, 1)['allowed']);

        sleep(2);

        self::assertTrue($this->limiter->hit('window', 1, 1)['allowed'], 'a new window starts fresh');
    }

    private function attempts(string $key): int
    {
        $statement = $this->pdo->prepare('SELECT attempts FROM rate_limits WHERE limiter_key = ?');
        $statement->execute([hash('sha256', $key)]);

        return (int) $statement->fetchColumn();
    }
}
