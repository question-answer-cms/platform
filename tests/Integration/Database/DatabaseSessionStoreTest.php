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
use QuestionAnswer\Core\Security\DatabaseSessionStore;

/**
 * The session store against a real server: expiry enforcement, ID regeneration, revocation.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class DatabaseSessionStoreTest extends TestCase
{
    private PDO $pdo;

    private DatabaseSessionStore $store;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run session tests against a server.');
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

        // The sessions table has a foreign key to users, so a user must exist first.
        $connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'alice@example.com', 'Alice', 'active', 'en', NOW(6), NOW(6)), "
            . "(99, 'bob@example.com', 'Bob', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->store = new DatabaseSessionStore($connection);
    }

    public function testTheIdleExpiryColumnExists(): void
    {
        $statement = $this->pdo->query('SHOW COLUMNS FROM sessions LIKE "idle_expires_at"');
        self::assertNotFalse($statement);
        self::assertNotSame([], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testASessionRoundTrips(): void
    {
        $id = str_repeat('a', 32);
        $now = time();

        $this->store->write($id, ['user_id' => '42', 'state' => 'pending_mfa', 'device_summary' => 'Firefox'], $now + 1800, $now + 43200);

        $session = $this->store->read($id);

        self::assertIsArray($session);
        self::assertSame('42', $session['user_id']);
        self::assertSame('pending_mfa', $session['state']);
        self::assertSame('Firefox', $session['device_summary']);
    }

    public function testAnIdleExpiredSessionIsAMissAndIsDeleted(): void
    {
        $id = str_repeat('b', 32);
        $now = time();

        $this->store->write($id, ['user_id' => '42', 'state' => 'authenticated'], $now - 1, $now + 43200);

        self::assertNull($this->store->read($id));

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM sessions WHERE id = ?');
        $statement->execute([$id]);

        self::assertSame(0, (int) $statement->fetchColumn(), 'an expired row is removed, not left behind');
    }

    public function testAnAbsolutelyExpiredSessionIsAMiss(): void
    {
        $id = str_repeat('c', 32);
        $now = time();

        $this->store->write($id, ['user_id' => '42', 'state' => 'authenticated'], $now + 1800, $now - 1);

        self::assertNull($this->store->read($id));
    }

    public function testRegenerateRenamesThePrimaryKey(): void
    {
        $old = str_repeat('d', 32);
        $now = time();
        $this->store->write($old, ['user_id' => '42', 'state' => 'pending_mfa'], $now + 1800, $now + 43200);

        $new = $this->store->regenerate($old);

        self::assertSame(32, strlen($new));
        self::assertNull($this->store->read($old), 'the old ID must be unusable');
        self::assertIsArray($this->store->read($new));
    }

    public function testRevokeForUserKeepsTheNamedSession(): void
    {
        $now = time();
        $current = str_repeat('e', 32);
        $other = str_repeat('f', 32);
        $unrelated = str_repeat('1', 32);

        $this->store->write($current, ['user_id' => '42', 'state' => 'authenticated'], $now + 1800, $now + 43200);
        $this->store->write($other, ['user_id' => '42', 'state' => 'authenticated'], $now + 1800, $now + 43200);
        $this->store->write($unrelated, ['user_id' => '99', 'state' => 'authenticated'], $now + 1800, $now + 43200);

        $revoked = $this->store->revokeForUser('42', $current);

        self::assertSame(1, $revoked);
        self::assertIsArray($this->store->read($current));
        self::assertNull($this->store->read($other));
        self::assertIsArray($this->store->read($unrelated));
    }

    public function testDestroyRemovesTheSession(): void
    {
        $id = str_repeat('2', 32);
        $now = time();
        $this->store->write($id, ['user_id' => '42', 'state' => 'authenticated'], $now + 1800, $now + 43200);

        $this->store->destroy($id);

        self::assertNull($this->store->read($id));
    }
}
