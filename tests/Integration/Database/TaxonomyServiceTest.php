<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Taxonomy\DatabaseTaxonomyStore;
use QuestionAnswer\Modules\Taxonomy\TaxonomyInput;
use QuestionAnswer\Modules\Taxonomy\TaxonomyRejected;
use QuestionAnswer\Modules\Taxonomy\TaxonomyService;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Taxonomy against a real server: per-locale slug uniqueness, membership and keyset pagination.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class TaxonomyServiceTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private DatabaseTaxonomyStore $store;

    private TaxonomyService $service;

    private int $nextId = 7000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run taxonomy tests against a server.');
        }

        $pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->pdo = $pdo;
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
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'editor@example.com', 'Editor', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $this->store = new DatabaseTaxonomyStore($this->connection);
        $this->service = new TaxonomyService(
            $this->store,
            new RecordingAuthorizer(['topic.create', 'topic.attach', 'collection.create', 'collection.edit']),
            $transactions,
            $bus,
        );
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['editor']);
    }

    private function question(string $status = 'published', string $visibility = 'public'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, NULL, ?, 0, 42, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, 'question', $id, $status, $visibility, 'en', 'Body', 'A title', 'q-' . $id],
        );

        return $id;
    }

    public function testATopicIsStoredWithItsSlug(): void
    {
        $id = $this->service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        $row = $this->store->topic($id);

        self::assertNotNull($row);
        self::assertSame('password-reset', $row['slug']);
        self::assertSame('en', $row['locale']);
    }

    public function testSlugsAreUniquePerLocaleInStorage(): void
    {
        $service = $this->service;

        $first = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));
        $second = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        $firstRow = $this->store->topic($first);
        $secondRow = $this->store->topic($second);

        self::assertNotNull($firstRow);
        self::assertNotNull($secondRow);
        self::assertStringEndsWith('-2', (string) $secondRow['slug']);
        self::assertNotSame($firstRow['slug'], $secondRow['slug']);

        $german = $service->createTopic($this->actor(), new TaxonomyInput('Passwort', 'de', 'password-reset'));

        $germanRow = $this->store->topic($german);

        self::assertNotNull($germanRow);
        self::assertSame('password-reset', $germanRow['slug']);
    }

    public function testAQuestionIsAttachedAndListed(): void
    {
        $topicId = $this->service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));
        $questionId = $this->question();

        $this->service->attachQuestion($this->actor(), $topicId, $questionId);

        $page = $this->service->questionsInTopic($topicId, null, 10);

        self::assertSame([$questionId], $page->questionIds);
        self::assertSame(1, $this->service->questionCount($topicId));
    }

    public function testTheListingExcludesUnpublishedAndPrivateQuestions(): void
    {
        $topicId = $this->service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        $public = $this->question();
        $draft = $this->question('draft');
        $private = $this->question('published', 'private');

        foreach ([$public, $draft, $private] as $questionId) {
            $this->service->attachQuestion($this->actor(), $topicId, $questionId);
        }

        $page = $this->service->questionsInTopic($topicId, null, 10);

        self::assertSame([$public], $page->questionIds);
        self::assertSame(1, $this->service->questionCount($topicId));
    }

    public function testTheListingPaginatesWithACursor(): void
    {
        $topicId = $this->service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        $ids = [];

        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->question();
            $this->service->attachQuestion($this->actor(), $topicId, $ids[$i]);
        }

        sort($ids);

        $first = $this->service->questionsInTopic($topicId, null, 2);
        self::assertSame([$ids[0], $ids[1]], $first->questionIds);
        self::assertNotNull($first->nextCursor);

        $second = $this->service->questionsInTopic($topicId, $first->nextCursor, 2);
        self::assertSame([$ids[2], $ids[3]], $second->questionIds);

        $third = $this->service->questionsInTopic($topicId, $second->nextCursor, 2);
        self::assertSame([$ids[4]], $third->questionIds);
        self::assertNull($third->nextCursor);
    }

    public function testTheLimitIsCapped(): void
    {
        $topicId = $this->service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        $page = $this->service->questionsInTopic($topicId, null, 1000);

        self::assertSame([], $page->questionIds);
    }

    public function testCollectionsStorePositions(): void
    {
        $collectionId = $this->service->createCollection($this->actor(), new TaxonomyInput('Getting Started', 'en'));
        $questionId = $this->question();

        $this->service->addToCollection($this->actor(), $collectionId, $questionId, 7);

        $row = $this->connection->fetchOne(
            'SELECT position FROM collection_questions WHERE collection_id = ? AND question_id = ?',
            [$collectionId, $questionId]
        );

        self::assertNotNull($row);
        self::assertSame(7, (int) $row['position']);
    }

    public function testCreatingATopicWithoutPermissionIsRefused(): void
    {
        $service = new TaxonomyService(
            $this->store,
            new RecordingAuthorizer([]),
            new PdoTransactionManager($this->pdo),
            new class implements InvalidationBus {
                public function publish(ResourceChange $change): void
                {
                }
            },
        );

        $this->expectException(AuthorizationDenied::class);

        $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));
    }

    public function testAnUnknownTopicRefusesAnAttach(): void
    {
        $this->expectException(TaxonomyRejected::class);

        $this->service->attachQuestion($this->actor(), 'missing', $this->question());
    }
}
