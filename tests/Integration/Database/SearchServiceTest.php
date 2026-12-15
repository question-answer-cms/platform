<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Search\SearchRejected;
use QuestionAnswer\Modules\Search\SearchService;

/**
 * Full-text search against a real server (MySQL 8.4 and MariaDB 10.11).
 *
 * Requires `QA_DB_DSN`; run it against both engines with separate containers to cover both.
 */
#[Group('database')]
final class SearchServiceTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private SearchService $search;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run search tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($this->pdo);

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

        $transactions = new PdoTransactionManager($this->pdo);

        (new MigrationRunner($this->connection, $transactions, new MigrationLock($this->pdo)))
            ->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) VALUES "
            . "(42, 'me@example.com', 'Me', 'active', 'en', NOW(6), NOW(6)), "
            . "(43, 'other@example.com', 'Other', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->seed();

        $this->search = new SearchService($this->connection);
    }

    private function seed(): void
    {
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) VALUES "
            . "(1, 'question', NULL, 1, 0, 43, 'published', 'public', 'en', 'alpha beta gamma delta', 'Alpha beta gamma', 'q-1', NOW(6), NOW(6)), "
            . "(2, 'answer', 1, 1, 1, 43, 'published', 'public', 'en', 'answer about alpha beta', NULL, NULL, NOW(6), NOW(6)), "
            . "(3, 'question', NULL, 3, 0, 43, 'published', 'private', 'en', 'alpha secret private', 'Secret alpha', 'q-3', NOW(6), NOW(6)), "
            . "(4, 'question', NULL, 4, 0, 43, 'published', 'unlisted', 'en', 'alpha unlisted hidden', 'Unlisted alpha', 'q-4', NOW(6), NOW(6)), "
            . "(5, 'question', NULL, 5, 0, 43, 'draft', 'public', 'en', 'alpha draft body', 'Draft alpha', 'q-5', NOW(6), NOW(6)), "
            . "(6, 'question', NULL, 6, 0, 43, 'moderated', 'public', 'en', 'alpha moderated body', 'Moderated alpha', 'q-6', NOW(6), NOW(6)), "
            . "(7, 'question', NULL, 7, 0, 43, 'published', 'public', 'en', 'alpha deleted body', 'Deleted alpha', 'q-7', NOW(6), NOW(6)), "
            . "(8, 'question', NULL, 8, 0, 42, 'published', 'private', 'en', 'alpha my private note', 'My private alpha', 'q-8', NOW(6), NOW(6)), "
            . "(9, 'question', NULL, 9, 0, 43, 'published', 'private', 'en', 'zebra private word', 'Zebra', 'q-9', NOW(6), NOW(6))"
        );

        $this->connection->execute("UPDATE content_nodes SET deleted_at = NOW(6), status = 'deleted' WHERE id = 7");
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    /**
     * @param list<array{id: string}> $rows
     *
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (array $row): string => $row['id'], $rows);
    }

    public function testAnonymousSearchReturnsOnlyPublicPublishedContent(): void
    {
        $ids = $this->ids($this->search->search(Actor::anonymous(), 'alpha'));

        self::assertContains('1', $ids);
        self::assertContains('2', $ids);
        self::assertNotContains('3', $ids, 'private');
        self::assertNotContains('4', $ids, 'unlisted');
        self::assertNotContains('5', $ids, 'draft');
        self::assertNotContains('6', $ids, 'moderated');
        self::assertNotContains('7', $ids, 'deleted');
        self::assertNotContains('8', $ids, 'the actor owns it but is anonymous');
    }

    public function testTheOwnerSeesTheirOwnPrivateContent(): void
    {
        $ids = $this->ids($this->search->search($this->actor('42'), 'alpha'));

        self::assertContains('8', $ids, 'own private content');
        self::assertNotContains('3', $ids, 'another user private content');
        self::assertNotContains('4', $ids, 'another user unlisted content');
    }

    public function testAnotherUsersPrivateContentIsNeverReturned(): void
    {
        self::assertSame([], $this->search->search($this->actor('42'), 'zebra'));
    }

    public function testTheOwnerSeesTheirOwnUnlistedAndPrivateContent(): void
    {
        $ids = $this->ids($this->search->search($this->actor('43'), 'alpha'));

        self::assertContains('3', $ids, 'own private');
        self::assertContains('4', $ids, 'own unlisted');
    }

    public function testTheResultsAreOrderedDeterministically(): void
    {
        $first = $this->search->search($this->actor('42'), 'alpha');
        $second = $this->search->search($this->actor('42'), 'alpha');

        self::assertSame($first, $second);

        $previous = PHP_FLOAT_MAX;

        foreach ($first as $row) {
            self::assertLessThanOrEqual($previous, $row['relevance']);
            $previous = $row['relevance'];
        }
    }

    public function testAQueryLongerThanTheBoundIsRefused(): void
    {
        $this->expectException(SearchRejected::class);
        $this->expectExceptionMessage('at most 200 characters');

        $this->search->search(Actor::anonymous(), str_repeat('a', 201));
    }

    public function testAQueryAtTheBoundIsAccepted(): void
    {
        self::assertSame([], $this->search->search(Actor::anonymous(), str_repeat('a', 200)));
    }

    public function testAnEmptyQueryReturnsNothing(): void
    {
        self::assertSame([], $this->search->search(Actor::anonymous(), '   '));
    }

    public function testInjectionShapedInputIsTreatedAsData(): void
    {
        $before = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM content_nodes');
        self::assertNotNull($before);

        $results = $this->search->search($this->actor('42'), "alpha'; DROP TABLE content_nodes; --");

        // Natural language mode treats the punctuation as separators, so "alpha" matches - what
        // matters is that the statement is data, not a clause, and the table is untouched.
        self::assertNotEmpty($results);

        $after = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM content_nodes');
        self::assertNotNull($after);
        self::assertSame((int) $before['total'], (int) $after['total'], 'the table is intact');
    }

    public function testBooleanOperatorsAreJustTextInNaturalLanguageMode(): void
    {
        $results = $this->search->search($this->actor('42'), 'alpha + - * @ ( ) ~ "beta"');

        self::assertNotEmpty($results, 'alpha is still searchable');
    }

    public function testControlCharactersAreNormalised(): void
    {
        $results = $this->search->search($this->actor('42'), "alpha\x00\tbeta");

        self::assertNotEmpty($results, 'the query still matches alpha after normalisation');
    }

    public function testLimitAndOffsetAreBounded(): void
    {
        $limited = $this->search->search($this->actor('42'), 'alpha', 1);

        self::assertCount(1, $limited);

        self::assertSame([], $this->search->search($this->actor('42'), 'alpha', 20, 1000));

        $clamped = $this->search->search($this->actor('42'), 'alpha', 10_000);
        self::assertLessThanOrEqual(50, count($clamped));
    }

    public function testTheSnippetIsBounded(): void
    {
        $long = str_repeat('alpha ', 80);
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) "
            . "VALUES (10, 'question', NULL, 10, 0, 43, 'published', 'public', 'en', ?, 'Alpha long', 'q-10', NOW(6), NOW(6))",
            [$long]
        );

        $results = $this->search->search($this->actor('42'), 'alpha');
        $found = null;

        foreach ($results as $row) {
            if ($row['id'] === '10') {
                $found = $row;
            }
        }

        self::assertNotNull($found);
        self::assertLessThanOrEqual(161, mb_strlen($found['snippet']));
    }
}
