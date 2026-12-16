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
use QuestionAnswer\Modules\Search\SearchPage;
use QuestionAnswer\Modules\Search\SearchQuery;
use QuestionAnswer\Modules\Search\SearchRejected;
use QuestionAnswer\Modules\Search\SearchService;

/**
 * Ranking filters and keyset pagination against a real server (SEARCH-002).
 *
 * Requires `QA_DB_DSN`; run it against MySQL 8.4 and MariaDB 10.11.
 */
#[Group('database')]
final class SearchRankingTest extends TestCase
{
    private PdoConnection $connection;

    private SearchService $search;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run ranking tests against a server.');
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

        $transactions = new PdoTransactionManager($pdo);

        (new MigrationRunner($this->connection, $transactions, new MigrationLock($pdo)))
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
        $this->question(1, 43, 'published', 'public', 'Alpha alpha alpha', 'alpha alpha alpha alpha', '2026-01-10 12:00:00', 1, ['php', 'mysql']);
        $this->question(2, 43, 'published', 'public', 'Beta', 'alpha alpha beta', '2026-01-11 12:00:00', 0, ['php']);
        $this->question(3, 43, 'published', 'public', 'Alpha gamma', 'alpha gamma', '2026-01-12 12:00:00', 0, []);
        $this->question(4, 42, 'draft', 'public', 'Alpha draft', 'alpha draft', '2026-01-13 12:00:00', 0, []);
        $this->question(5, 43, 'published', 'private', 'Alpha private', 'alpha private', '2026-01-13 12:00:00', 0, []);
        $this->question(8, 43, 'draft', 'public', 'Alpha other draft', 'alpha other draft', '2026-01-13 12:00:00', 0, []);
        $this->question(7, 43, 'published', 'public', 'Delta', 'delta unrelated', '2026-01-15 12:00:00', 0, []);

        // An answer under question 1: it matches the topic through its root question.
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) "
            . "VALUES (6, 'answer', 1, 1, 1, 43, 'published', 'public', 'en', 'alpha answer', '2026-01-14 12:00:00', NOW(6))"
        );

        // Two identical rows: equal relevance, so the id tiebreak must decide.
        $this->question(40, 43, 'published', 'public', 'Twin alpha', 'twin alpha text', '2026-01-16 12:00:00', 0, []);
        $this->question(41, 43, 'published', 'public', 'Twin alpha', 'twin alpha text', '2026-01-16 12:00:00', 0, []);
    }

    /**
     * @param list<string> $topics
     */
    private function question(int $id, int $authorId, string $status, string $visibility, string $title, string $body, string $createdAt, int $answerCount, array $topics): void
    {
        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, answer_count, created_at, updated_at) '
            . 'VALUES (?, ?, NULL, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6))',
            [(string) $id, 'question', (string) $id, $authorId, $status, $visibility, 'en', $body, $title, 'q-' . $id, $answerCount, $createdAt]
        );

        foreach ($topics as $slug) {
            $topicId = $this->topicId($slug);
            $this->connection->execute(
                'INSERT INTO question_topics (topic_id, question_id, created_at) VALUES (?, ?, NOW(6))',
                [$topicId, (string) $id]
            );
        }
    }

    /**
     * @var array<string, string>
     */
    private array $topics = [];

    private function topicId(string $slug): string
    {
        if (!isset($this->topics[$slug])) {
            $id = (string) (20000 + count($this->topics));
            $this->connection->execute(
                "INSERT INTO topics (id, locale, slug, name, created_at, updated_at) VALUES (?, 'en', ?, ?, NOW(6), NOW(6))",
                [$id, $slug, $slug]
            );
            $this->topics[$slug] = $id;
        }

        return $this->topics[$slug];
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    /**
     * @return list<string>
     */
    private function ids(SearchPage $page): array
    {
        return array_map(static fn (array $row): string => $row['id'], $page->results);
    }

    public function testResultsRankByRelevanceWithADeterministicTiebreak(): void
    {
        $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 50));

        $ids = $this->ids($page);

        // The heaviest match (1) is first; the identical twins (40, 41) are adjacent, lower id first.
        self::assertSame('1', $ids[0]);
        $position40 = array_search('40', $ids, true);
        $position41 = array_search('41', $ids, true);
        self::assertIsInt($position40);
        self::assertIsInt($position41);
        self::assertSame($position40 + 1, $position41, 'equal relevance is ordered by id');

        $previous = PHP_FLOAT_MAX;

        foreach ($page->results as $row) {
            self::assertLessThanOrEqual($previous, $row['relevance']);
            $previous = $row['relevance'];
        }
    }

    public function testTheTopicFilterMatchesQuestionsAndTheirAnswers(): void
    {
        $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', topic: 'php', limit: 50));

        $ids = $this->ids($page);

        self::assertContains('1', $ids, 'question tagged php');
        self::assertContains('2', $ids, 'question tagged php');
        self::assertContains('6', $ids, 'answer under a php-tagged question');
        self::assertNotContains('3', $ids, 'untagged question');
    }

    public function testTheStatusFilterDistinguishesDrafts(): void
    {
        $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', status: 'draft', limit: 50));

        self::assertSame(['4'], $this->ids($page), '42 sees their own draft, not 43 draft');

        $anonymous = $this->search->searchFiltered(Actor::anonymous(), new SearchQuery('alpha', status: 'draft', limit: 50));
        self::assertSame([], $this->ids($anonymous));
    }

    public function testTheDateFilterIsInclusiveOnBothEnds(): void
    {
        $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery(
            'alpha',
            createdAfter: '2026-01-11',
            createdBefore: '2026-01-12',
            limit: 50,
        ));

        // 3 has the term in its title (weight 3) and ranks above 2 (body only).
        self::assertSame(['3', '2'], $this->ids($page));
    }

    public function testTheAnsweredFilterKeepsOnlyQuestions(): void
    {
        $answered = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', answered: 'answered', limit: 50));
        self::assertSame(['1'], $this->ids($answered));

        $unanswered = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', answered: 'unanswered', limit: 50));
        $ids = $this->ids($unanswered);

        self::assertContains('2', $ids);
        self::assertContains('3', $ids);
        self::assertContains('4', $ids);
        self::assertNotContains('1', $ids);
        self::assertNotContains('6', $ids, 'an answer is not an unanswered question');
    }

    public function testKeysetPaginationVisitsEveryResultOnce(): void
    {
        $all = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 50));
        $expected = $this->ids($all);

        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 2, cursor: $cursor));
            $seen = array_merge($seen, $this->ids($page));
            $cursor = $page->nextCursor;
            $pages++;

            if ($page->hasMore) {
                self::assertNotNull($cursor);
            } else {
                self::assertNull($cursor);
            }
        } while ($cursor !== null && $pages < 20);

        self::assertSame($expected, $seen, 'no duplicates, no gaps, same order');
        self::assertGreaterThan(1, $pages);
    }

    public function testPagesStayStableWhenUnrelatedContentIsAdded(): void
    {
        $firstPage = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 2));
        $fullBefore = $this->ids($this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 50)));
        $expectedSecond = array_slice($fullBefore, 2, 2);

        // A new question that does not match `alpha` is added between the page requests.
        $this->question(60, 43, 'published', 'public', 'Delta extra', 'delta extra unrelated', '2026-01-20 12:00:00', 0, []);

        $secondPage = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 2, cursor: $firstPage->nextCursor));

        self::assertSame($expectedSecond, $this->ids($secondPage));
        self::assertSame([], array_intersect($this->ids($firstPage), $this->ids($secondPage)));
    }

    public function testAddingMatchingContentDoesNotDuplicateTheFirstPage(): void
    {
        $firstPage = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 3));
        $firstIds = $this->ids($firstPage);

        $this->question(61, 43, 'published', 'public', 'Alpha alpha alpha alpha', 'alpha alpha alpha alpha alpha', '2026-01-21 12:00:00', 0, []);

        $secondPage = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 3, cursor: $firstPage->nextCursor));

        self::assertSame([], array_intersect($firstIds, $this->ids($secondPage)), 'no row from page 1 repeats on page 2');
    }

    public function testInvalidFiltersAreRefused(): void
    {
        $cases = [
            ['topic' => 'Not A Slug'],
            ['status' => 'open'],
            ['answered' => 'maybe'],
            ['createdAfter' => '2026-02-30'],
            ['createdBefore' => 'yesterday'],
        ];

        foreach ($cases as $arguments) {
            $refused = false;

            try {
                new SearchQuery('alpha', ...$arguments);
            } catch (SearchRejected) {
                $refused = true;
            }

            self::assertTrue($refused, 'expected refusal for ' . json_encode($arguments));
        }
    }

    public function testAnEmptyDateRangeIsRefused(): void
    {
        $this->expectException(SearchRejected::class);
        $this->expectExceptionMessage('date range is empty');

        new SearchQuery('alpha', createdAfter: '2026-01-12', createdBefore: '2026-01-11');
    }

    public function testAnInvalidCursorIsRefused(): void
    {
        $this->expectException(SearchRejected::class);
        $this->expectExceptionMessage('cursor is not valid');

        $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', cursor: 'not-a-real-cursor'));
    }

    public function testTheLimitIsClamped(): void
    {
        $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery('alpha', limit: 10_000));

        self::assertLessThanOrEqual(50, count($page->results));
    }

    public function testAnEmptyQueryReturnsNoPage(): void
    {
        $page = $this->search->searchFiltered($this->actor('42'), new SearchQuery('   '));

        self::assertSame([], $page->results);
        self::assertNull($page->nextCursor);
        self::assertFalse($page->hasMore);
    }
}
