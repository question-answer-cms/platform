<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;
use QuestionAnswer\Modules\Questions\DatabaseQuestionStore;
use QuestionAnswer\Modules\Questions\QuestionInput;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\QuestionService;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Question CRUD against a real server: the title/slug migration, the per-locale unique key and the
 * revision JSON.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class QuestionServiceTest extends TestCase
{
    private PdoConnection $connection;

    private QuestionService $service;

    private int $nextId = 5000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run question tests against a server.');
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
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'author@example.com', 'Author', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $nodeStore = new DatabaseContentNodeStore($this->connection);

        $this->service = new QuestionService(
            new ContentNodeService(
                $nodeStore,
                $transactions,
                $bus,
                new ContentNodeRules(),
                fn (): string => (string) $this->nextId++,
            ),
            $nodeStore,
            new DatabaseQuestionStore($this->connection),
            new RecordingAuthorizer(),
            $transactions,
            $bus,
        );
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['author']);
    }

    private function input(string $title, ?string $slug = null, string $locale = 'en'): QuestionInput
    {
        return new QuestionInput(
            $title,
            [new ContentBlock('paragraph', ['text' => 'Body text.'])],
            $locale,
            $slug,
        );
    }

    public function testAQuestionIsStoredWithTitleSlugAndRevision(): void
    {
        $node = $this->service->create($this->actor(), $this->input('How do I reset my password?', 'password-reset'));

        $row = $this->connection->fetchOne('SELECT title, slug, locale FROM content_nodes WHERE id = ?', [$node->id]);

        self::assertNotNull($row);
        self::assertSame('password-reset', $row['slug']);
        self::assertSame('How do I reset my password?', $row['title']);

        $revision = $this->service->latestRevision($node->id);

        self::assertNotNull($revision);
        self::assertSame('paragraph', $revision['blocks'][0]['type']);
    }

    public function testTheSlugIsUniquePerLocale(): void
    {
        $this->service->create($this->actor(), $this->input('First question title', 'shared-slug', 'en'));

        // A second question with the same requested slug gets a deterministic suffix rather than failing.
        $second = $this->service->create($this->actor(), $this->input('Second question title', 'shared-slug', 'en'));

        $secondRow = $this->connection->fetchOne('SELECT slug FROM content_nodes WHERE id = ?', [$second->id]);

        self::assertNotNull($secondRow);
        self::assertStringEndsWith('-2', (string) $secondRow['slug']);

        // The same slug in another locale is fine.
        $german = $this->service->create($this->actor(), $this->input('Dritte Frage', 'shared-slug', 'de'));

        $germanRow = $this->connection->fetchOne('SELECT slug FROM content_nodes WHERE id = ?', [$german->id]);

        self::assertNotNull($germanRow);
        self::assertSame('shared-slug', $germanRow['slug']);
    }

    public function testAPublishedSlugCannotChange(): void
    {
        $node = $this->service->create($this->actor(), $this->input('A question about slugs', 'fixed-slug'));
        $this->service->publish($this->actor(), $node->id);

        $this->expectException(QuestionRejected::class);

        $this->service->edit($this->actor(), $node->id, $this->input('A question about slugs', 'new-slug'));
    }

    public function testEveryEditStoresARevision(): void
    {
        $node = $this->service->create($this->actor(), $this->input('A question about revisions'));

        $this->service->edit($this->actor(), $node->id, $this->input('A question about revisions, edited'));

        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) AS revisions FROM content_revisions WHERE node_id = ?',
            [$node->id]
        );

        self::assertNotNull($count);
        self::assertSame(2, (int) $count['revisions']);
    }

    public function testClosingAndDeletingMoveTheStatus(): void
    {
        $node = $this->service->create($this->actor(), $this->input('A question to close'));
        $this->service->publish($this->actor(), $node->id);
        $this->service->close($this->actor(), $node->id);

        $closedRow = $this->connection->fetchOne('SELECT status FROM content_nodes WHERE id = ?', [$node->id]);

        self::assertNotNull($closedRow);
        self::assertSame('moderated', $closedRow['status']);

        $this->service->delete($this->actor(), $node->id);

        $deletedRow = $this->connection->fetchOne('SELECT status FROM content_nodes WHERE id = ?', [$node->id]);

        self::assertNotNull($deletedRow);
        self::assertSame('deleted', $deletedRow['status']);
    }
}
