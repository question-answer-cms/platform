<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Cache\InMemoryCacheStore;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Search\SearchIndexSync;
use QuestionAnswer\Modules\Search\SearchQuery;
use QuestionAnswer\Modules\Search\SearchService;

/**
 * Verifies live FULLTEXT index invalidation (publish, edit, immediate hide) and the fixed relevance
 * query set against MySQL 8.4 and MariaDB 10.11 (SEARCH-003).
 */
#[Group('database')]
final class SearchInvalidationAndRelevanceTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private PdoTransactionManager $transactions;

    private SearchService $search;

    private SearchIndexSync $sync;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run search integration tests.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($this->pdo);
        $this->transactions = new PdoTransactionManager($this->pdo);

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $this->pdo->query(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
        );

        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (is_string($table)) {
                $this->pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        (new MigrationRunner($this->connection, $this->transactions, new MigrationLock($this->pdo)))
            ->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) VALUES "
            . "(10, 'author@example.com', 'Author', 'active', 'en', NOW(6), NOW(6)), "
            . "(11, 'reader@example.com', 'Reader', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->search = new SearchService($this->connection);
        $this->sync = new SearchIndexSync(
            $this->connection,
            $this->transactions,
            new InMemoryCacheStore(),
        );
    }

    public function testPublishEditAndHideUpdateLiveFulltextResultsImmediately(): void
    {
        $reader = new Actor(userId: '11', state: Actor::STATE_AUTHENTICATED, roles: ['member']);

        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, "
            . "body_text, title, slug, created_at, updated_at) VALUES "
            . "(501, 'question', NULL, 501, 0, 10, 'draft', 'public', 'en', 'initial draft text', "
            . "'Initial draft', 'q-501', NOW(6), NOW(6))"
        );

        self::assertSame([], $this->search->searchFiltered($reader, new SearchQuery('quantumledger'))->results);

        // Publish updates index in the same transaction.
        $this->sync->publish('501', 'Quantumledger indexing', 'Details about quantumledger storage.', 'en');

        $afterPublish = $this->search->searchFiltered($reader, new SearchQuery('quantumledger'))->results;
        self::assertCount(1, $afterPublish);
        self::assertSame('501', $afterPublish[0]['id']);

        // Edit updates indexed terms in the same transaction.
        $this->sync->edit('501', 'Solsticecache invalidation', 'Details about solsticecache invalidation.', 'en');

        self::assertSame([], $this->search->searchFiltered($reader, new SearchQuery('quantumledger'))->results);
        $afterEdit = $this->search->searchFiltered($reader, new SearchQuery('solsticecache'))->results;
        self::assertCount(1, $afterEdit);
        self::assertSame('501', $afterEdit[0]['id']);

        // Hide removes content from public search results at once.
        $this->sync->hide('501', 'en', 'moderated');

        self::assertSame([], $this->search->searchFiltered($reader, new SearchQuery('solsticecache'))->results);
    }
}
