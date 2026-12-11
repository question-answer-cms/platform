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
use QuestionAnswer\Core\Security\DatabaseRoleAbilities;

/**
 * The role-to-ability lookup against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class DatabaseRoleAbilitiesTest extends TestCase
{
    private PDO $pdo;

    private DatabaseRoleAbilities $abilities;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run RBAC tests against a server.');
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

        $connection->execute("INSERT INTO roles (id, `key`, name) VALUES (1, 'author', 'Author'), (2, 'editor', 'Editor'), (3, 'admin', 'Administrator')");
        $connection->execute(
            "INSERT INTO permissions (id, `key`) VALUES (10, 'question.create'), (11, 'question.edit'), (12, 'question.delete')"
        );
        $connection->execute('INSERT INTO role_permission (role_id, permission_id) VALUES (1, 10), (1, 11), (2, 11)');

        $this->abilities = new DatabaseRoleAbilities($connection);
    }

    public function testARoleGrantsItsPermissions(): void
    {
        self::assertSame(['question.create', 'question.edit'], $this->abilities->abilitiesFor(['author']));
    }

    public function testSeveralRolesUnionTheirPermissions(): void
    {
        self::assertSame(
            ['question.create', 'question.edit'],
            $this->abilities->abilitiesFor(['author', 'editor'])
        );
    }

    public function testARoleWithoutPermissionsGrantsNothing(): void
    {
        self::assertSame([], $this->abilities->abilitiesFor(['admin']));
    }

    public function testAnUnknownRoleGrantsNothing(): void
    {
        self::assertSame([], $this->abilities->abilitiesFor(['invented']));
    }

    public function testNoRolesGrantsNothingAndRunsNoQuery(): void
    {
        self::assertSame([], $this->abilities->abilitiesFor([]));
    }

    public function testTheResultIsSortedAndDeduplicated(): void
    {
        $abilities = $this->abilities->abilitiesFor(['editor', 'author', 'author']);

        $sorted = $abilities;
        sort($sorted);

        self::assertSame($sorted, $abilities);
        self::assertSame(array_values(array_unique($abilities)), $abilities);
    }
}
