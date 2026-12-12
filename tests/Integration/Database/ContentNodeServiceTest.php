<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Questions\ContentNodeRejected;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\ContentNodeType;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;

/**
 * The content node store and service against a real server.
 *
 * The in-memory suite proves the rules; this proves the SQL — column mapping, the self-referencing
 * parent, and the ancestor walk that a cycle check depends on.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class ContentNodeServiceTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private ContentNodeService $service;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    private int $nextId = 1000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run content tests against a server.');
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

        (new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($this->pdo),
            new MigrationLock($this->pdo),
        ))->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'author@example.com', 'Author', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class ($this) implements InvalidationBus {
            public function __construct(private readonly ContentNodeServiceTest $test)
            {
            }

            public function publish(ResourceChange $change): void
            {
                $this->test->record($change);
            }
        };

        $this->service = new ContentNodeService(
            new DatabaseContentNodeStore($this->connection),
            new PdoTransactionManager($this->pdo),
            $bus,
            new \QuestionAnswer\Modules\Questions\ContentNodeRules(),
            fn (): string => (string) $this->nextId++,
        );
    }

    public function record(ResourceChange $change): void
    {
        $this->changes[] = $change;
    }

    public function testAQuestionAndAnAnswerRoundTrip(): void
    {
        $question = $this->service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $this->service->create(ContentNodeType::Answer, $question->id, '42', 'en');

        $stored = (new DatabaseContentNodeStore($this->connection))->find($answer->id);

        self::assertNotNull($stored);
        self::assertSame(ContentNodeType::Answer, $stored->type);
        self::assertSame($question->id, $stored->parentId);
        self::assertSame($question->rootId, $stored->rootId);
        self::assertSame(1, $stored->depth);
    }

    public function testTheParentChainIsWalked(): void
    {
        $question = $this->service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $this->service->create(ContentNodeType::Answer, $question->id, '42', 'en');
        $comment = $this->service->create(ContentNodeType::Comment, $answer->id, '42', 'en');

        self::assertSame(
            [$answer->id, $question->id],
            (new DatabaseContentNodeStore($this->connection))->ancestorIds($comment->id)
        );
    }

    public function testAStatusTransitionIsPersisted(): void
    {
        $question = $this->service->create(ContentNodeType::Question, null, '42', 'en');

        $this->service->transitionStatus($question->id, 'moderated');

        $stored = (new DatabaseContentNodeStore($this->connection))->find($question->id);

        self::assertNotNull($stored);
        self::assertSame('moderated', $stored->status);
    }

    public function testTheChangeIsPublished(): void
    {
        $question = $this->service->create(ContentNodeType::Question, null, '42', 'en');

        self::assertCount(1, $this->changes);
        self::assertSame(['created'], $this->changes[0]->changedFields);
        self::assertSame($question->id, $this->changes[0]->resourceId);
    }

    public function testANodeWithChildrenCannotBeMoved(): void
    {
        $first = $this->service->create(ContentNodeType::Question, null, '42', 'en');
        $second = $this->service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $this->service->create(ContentNodeType::Answer, $first->id, '42', 'en');
        $this->service->create(ContentNodeType::Comment, $answer->id, '42', 'en');

        $this->expectException(ContentNodeRejected::class);

        $this->service->move($answer->id, $second->id);
    }

    public function testAnAnswerCannotBeCreatedBeneathAnAnswer(): void
    {
        $question = $this->service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $this->service->create(ContentNodeType::Answer, $question->id, '42', 'en');

        $this->expectException(ContentNodeRejected::class);

        $this->service->create(ContentNodeType::Answer, $answer->id, '42', 'en');
    }
}
