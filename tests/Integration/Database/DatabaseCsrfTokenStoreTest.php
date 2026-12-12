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
use QuestionAnswer\Core\Security\DatabaseCsrfTokenStore;
use QuestionAnswer\Core\Security\SessionCsrfTokenManager;

/**
 * The CSRF token store against a real server, through the manager that uses it.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class DatabaseCsrfTokenStoreTest extends TestCase
{
    private PdoConnection $connection;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run CSRF tests against a server.');
        }

        $pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($pdo);

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');

        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (is_string($table)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        (new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($pdo),
            new MigrationLock($pdo),
        ))->up(array_map(static fn (string $class): Migration => new $class(), $classes));
    }

    public function testATokenIsPersistedAndVerified(): void
    {
        $manager = new SessionCsrfTokenManager(new DatabaseCsrfTokenStore($this->connection));

        $token = $manager->token('session-one');

        self::assertTrue($manager->verify('session-one', $token));
    }

    public function testTokensAreScopedByPurposeInStorage(): void
    {
        $manager = new SessionCsrfTokenManager(new DatabaseCsrfTokenStore($this->connection));

        $login = $manager->token('session-two', 'login');

        self::assertFalse($manager->verify('session-two', $login, 'settings'));
    }

    public function testRotationReplacesTheStoredToken(): void
    {
        $manager = new SessionCsrfTokenManager(new DatabaseCsrfTokenStore($this->connection));

        $old = $manager->token('session-three');
        $new = $manager->rotate('session-three');

        self::assertFalse($manager->verify('session-three', $old));
        self::assertTrue($manager->verify('session-three', $new));
    }

    public function testForgettingRemovesEveryPurpose(): void
    {
        $store = new DatabaseCsrfTokenStore($this->connection);
        $manager = new SessionCsrfTokenManager($store);

        $token = $manager->token('session-four');
        $manager->forget('session-four');

        self::assertNull($store->find('session-four', 'default'));
        self::assertFalse($manager->verify('session-four', $token));
    }
}
