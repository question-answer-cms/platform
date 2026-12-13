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
use QuestionAnswer\Modules\Users\DatabaseAccountTokenStore;

/**
 * Account tokens against a real server: the hash, the single use and the expiry.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class AccountTokenStoreTest extends TestCase
{
    private PdoConnection $connection;

    private DatabaseAccountTokenStore $store;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run token tests against a server.');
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

        (new MigrationRunner($this->connection, new PdoTransactionManager($pdo), new MigrationLock($pdo)))
            ->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'alice@example.com', 'Alice', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->store = new DatabaseAccountTokenStore($this->connection);
    }

    public function testATokenIsSpentOnce(): void
    {
        $hash = hash('sha256', 'a-256-bit-token', true);

        $this->store->issue('reset_password', '42', $hash, time() + 3600);

        self::assertSame('42', $this->store->consume('reset_password', $hash));
        self::assertNull($this->store->consume('reset_password', $hash), 'a second use must lose');
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $hash = hash('sha256', 'expired-token', true);

        $this->store->issue('verify_email', '42', $hash, time() - 1);

        self::assertNull($this->store->consume('verify_email', $hash));
    }

    public function testAPurposeIsBoundToTheToken(): void
    {
        $hash = hash('sha256', 'purpose-token', true);

        $this->store->issue('change_email', '42', $hash, time() + 3600);

        self::assertNull($this->store->consume('reset_password', $hash));
        self::assertSame('42', $this->store->consume('change_email', $hash));
    }

    public function testInvalidateForSpendsOutstandingTokensOfAPurpose(): void
    {
        $first = hash('sha256', 'first', true);
        $second = hash('sha256', 'second', true);

        $this->store->issue('reset_password', '42', $first, time() + 3600);
        $this->store->issue('reset_password', '42', $second, time() + 3600);

        $this->store->invalidateFor('42', 'reset_password');

        self::assertNull($this->store->consume('reset_password', $first));
        self::assertNull($this->store->consume('reset_password', $second));
    }

    public function testTheStoredRowHoldsTheDigestOnly(): void
    {
        $raw = bin2hex(random_bytes(32));
        $hash = hash('sha256', $raw, true);

        $this->store->issue('reset_password', '42', $hash, time() + 3600);

        $row = $this->connection->fetchOne(
            'SELECT token_hash FROM tokens WHERE user_id = ? AND purpose = ?',
            ['42', 'reset_password']
        );

        self::assertNotNull($row);
        self::assertSame($hash, $row['token_hash']);
        self::assertStringNotContainsString($raw, (string) $row['token_hash']);
    }
}
