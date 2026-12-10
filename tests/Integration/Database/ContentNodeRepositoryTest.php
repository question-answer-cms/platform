<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\Fixtures\ContentNodeFixtureGenerator;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Database\Repository\ContentNodeRepository;

/**
 * The write-model repository and the fixture generator, against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class ContentNodeRepositoryTest extends TestCase
{
    private ?PDO $pdo = null;

    private ContentNodeRepository $repository;

    private PdoConnection $connection;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run repository tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($this->pdo);

        $pdo = $this->pdo;
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
        $dropped = $tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN);

        foreach ($dropped as $table) {
            if (is_string($table)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';
        $migrations = array_map(static fn (string $class): Migration => new $class(), $classes);

        (new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($pdo),
            new MigrationLock($pdo),
        ))->up($migrations);

        $generator = new ContentNodeFixtureGenerator();
        $author = $generator->author();

        $this->connection->execute(
            'INSERT INTO users (id, email, display_name, password_hash, status, locale, mfa_required, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $author['id'],
                $author['email'],
                $author['display_name'],
                $author['password_hash'],
                $author['status'],
                $author['locale'],
                $author['mfa_required'],
                $author['created_at'],
                $author['updated_at'],
            ]
        );

        $this->repository = new ContentNodeRepository($this->connection, new PdoTransactionManager($pdo));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fixtures(int $nodes, int $seed): array
    {
        // Re-indexed: the generator yields ids as keys, and the tests address rows by position.
        return array_values(iterator_to_array((new ContentNodeFixtureGenerator())->generate($nodes, $seed)));
    }

    private function checksum(): string
    {
        $rows = $this->connection->fetchAll('SELECT id, type, root_id, depth, body_text FROM content_nodes ORDER BY id');

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * Empty the table for a second run.
     *
     * Children first: `content_nodes.parent_id` is a restrictive self-reference, so deleting a
     * question while its answers exist is exactly what the constraint is there to prevent.
     */
    private function clearNodes(): void
    {
        $this->connection->execute('DELETE FROM content_nodes WHERE depth > 0');
        $this->connection->execute('DELETE FROM content_nodes');
    }

    public function testInsertAndFindRoundTrip(): void
    {
        $this->repository->insertMany($this->fixtures(1, 5));

        $found = $this->repository->find(1);

        self::assertIsArray($found);
        self::assertSame('question', $found['type']);
        self::assertSame(0, (int) $found['depth']);
    }

    public function testInsertManyWritesEveryRowInOneTransaction(): void
    {
        $written = $this->repository->insertMany($this->fixtures(1000, 42));

        self::assertSame(1000, $written);
        self::assertSame(1000, $this->repository->count());
    }

    public function testTheSameSeedWritesIdenticalRowsAcrossTwoRuns(): void
    {
        $this->repository->insertMany($this->fixtures(500, 2026));
        $first = $this->checksum();

        $this->clearNodes();
        $this->repository->insertMany($this->fixtures(500, 2026));
        $second = $this->checksum();

        self::assertSame($first, $second, 'a benchmark corpus must be reproducible from its seed');
    }

    public function testADifferentSeedWritesDifferentRows(): void
    {
        $this->repository->insertMany($this->fixtures(200, 1));
        $first = $this->checksum();

        $this->clearNodes();
        $this->repository->insertMany($this->fixtures(200, 2));

        self::assertNotSame($first, $this->checksum());
    }

    public function testPublishSetsTheTimestampAndStatus(): void
    {
        $this->repository->insertMany($this->fixtures(1, 9));

        $this->repository->publish(1);

        $row = $this->repository->find(1);
        self::assertIsArray($row);
        self::assertSame('published', $row['status']);
        self::assertNotNull($row['published_at']);
    }

    public function testSoftDeleteKeepsTheRow(): void
    {
        $this->repository->insertMany($this->fixtures(5, 9));

        $this->repository->softDelete(1);

        $row = $this->repository->find(1);
        self::assertIsArray($row, 'a soft delete must not remove the row');
        self::assertSame('deleted', $row['status']);
        self::assertNotNull($row['deleted_at']);
        self::assertSame(5, $this->repository->count());
    }

    public function testVisibilityChangeIsRecorded(): void
    {
        $this->repository->insertMany($this->fixtures(1, 9));

        $this->repository->setVisibility(1, 'private');

        $row = $this->repository->find(1);
        self::assertIsArray($row);
        self::assertSame('private', $row['visibility']);
    }

    public function testTheThreadIsReturnedInDepthThenIdOrder(): void
    {
        $this->repository->insertMany($this->fixtures(8, 77));

        $thread = $this->repository->thread(1);

        self::assertNotEmpty($thread);
        $depths = array_map(static fn (array $row): int => (int) $row['depth'], $thread);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $thread);

        $sorted = $depths;
        sort($sorted);

        self::assertSame($sorted, $depths, 'the query must return depth order');
        self::assertSame(1, $ids[0], 'the root question comes first');
    }
}
