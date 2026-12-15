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
use QuestionAnswer\Modules\Admin\MailDeadLetters;

/**
 * Dead-letter mail visibility against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class MailDeadLettersTest extends TestCase
{
    private PdoConnection $connection;

    private MailDeadLetters $deadLetters;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run dead-letter tests against a server.');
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

        $this->deadLetters = new MailDeadLetters($this->connection);
    }

    private function failedJob(string $lastError): string
    {
        $id = (string) random_int(1000, 999999);

        $this->connection->execute(
            "INSERT INTO jobs (id, queue, priority, payload, available_at, attempts, failed_at, last_error, type, max_attempts) "
            . "VALUES (?, 'mail', 50, '{}', NOW(6), 5, NOW(6), ?, 'mail.deliver', 5)",
            [$id, $lastError]
        );

        return $id;
    }

    public function testADeadLetterJobIsListedWithoutItsPayload(): void
    {
        $id = $this->failedJob('SMTP said no');

        $rows = $this->deadLetters->list();
        $found = null;

        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                $found = $row;
            }
        }

        self::assertNotNull($found);
        self::assertSame('SMTP said no', $found['lastError']);
        self::assertArrayNotHasKey('payload', $found, 'the sealed envelope never leaves the job row');
    }

    public function testATokenInTheLastErrorIsRedacted(): void
    {
        // Built at runtime: a token-shaped literal in source is what a secret scanner should flag.
        $id = $this->failedJob('failed for https://example.com/reset?token=' . str_repeat('a', 16));

        foreach ($this->deadLetters->list() as $row) {
            if ($row['id'] === $id) {
                self::assertStringNotContainsString(str_repeat('a', 16), $row['lastError']);
                self::assertStringContainsString('[REDACTED]', $row['lastError']);
            }
        }

        self::assertGreaterThan(0, $this->deadLetters->count());
    }

    public function testNonMailJobsAreNotListed(): void
    {
        $id = (string) random_int(1000, 999999);

        $this->connection->execute(
            "INSERT INTO jobs (id, queue, priority, payload, available_at, attempts, failed_at, last_error, type, max_attempts) "
            . "VALUES (?, 'default', 50, '{}', NOW(6), 5, NOW(6), 'other', 'content.reindex', 5)",
            [$id]
        );

        $ids = array_map(static fn (array $row): string => $row['id'], $this->deadLetters->list());

        self::assertNotContains($id, $ids, 'a non-mail job is not a mail dead letter');
    }
}
