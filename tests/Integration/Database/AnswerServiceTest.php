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
use QuestionAnswer\Modules\Questions\AnswerInput;
use QuestionAnswer\Modules\Questions\AnswerService;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\DatabaseAnswerStore;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Answer CRUD against a real server: the counter, the closed-question refusal and the revision rows.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class AnswerServiceTest extends TestCase
{
    private PdoConnection $connection;

    private AnswerService $service;

    private DatabaseAnswerStore $store;

    private int $nextId = 9000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run answer tests against a server.');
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
            . "VALUES (42, 'member@example.com', 'Member', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $nodeStore = new DatabaseContentNodeStore($this->connection);
        $this->store = new DatabaseAnswerStore($this->connection);

        $nodes = new ContentNodeService(
            $nodeStore,
            $transactions,
            $bus,
            new ContentNodeRules(),
            fn (): string => (string) $this->nextId++,
        );

        $this->service = new AnswerService(
            $nodes,
            $nodeStore,
            $this->store,
            new RecordingAuthorizer([]),
            $transactions,
            $bus,
        );

        // RecordingAuthorizer([]) denies everything; for this task the actor is authorised.
        $this->service = new AnswerService(
            $nodes,
            $nodeStore,
            $this->store,
            new RecordingAuthorizer([
                'answer.create', 'answer.edit', 'answer.delete',
            ]),
            $transactions,
            $bus,
        );
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function input(string $text = 'Have you tried the reset link?'): AnswerInput
    {
        return new AnswerInput([new ContentBlock('paragraph', ['text' => $text])]);
    }

    private function question(string $status = 'published'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, NULL, ?, 0, 42, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, 'question', $id, $status, 'public', 'en', 'Body', 'A question title', 'q-' . $id],
        );

        return $id;
    }

    public function testAnAnswerIsStoredAndTheCounterIncrements(): void
    {
        $questionId = $this->question();

        $answer = $this->service->create($this->actor(), $questionId, $this->input());

        $row = $this->connection->fetchOne(
            'SELECT parent_id, root_id, depth, type FROM content_nodes WHERE id = ?',
            [$answer->id]
        );

        self::assertNotNull($row);
        self::assertSame('answer', $row['type']);
        self::assertSame($questionId, (string) $row['parent_id']);
        self::assertSame($questionId, (string) $row['root_id']);
        self::assertSame(1, (int) $row['depth']);
        self::assertSame(1, $this->store->answerCount($questionId));
    }

    public function testThreeAnswersAndTwoDeletionsLeaveOne(): void
    {
        $questionId = $this->question();

        $first = $this->service->create($this->actor(), $questionId, $this->input());
        $second = $this->service->create($this->actor(), $questionId, $this->input());
        $this->service->create($this->actor(), $questionId, $this->input());

        self::assertSame(3, $this->store->answerCount($questionId));

        $this->service->delete($this->actor(), $first->id);
        $this->service->delete($this->actor(), $second->id);

        self::assertSame(1, $this->store->answerCount($questionId));
    }

    public function testAClosedQuestionRefusesNewAnswers(): void
    {
        $questionId = $this->question('moderated');

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('not open for answers');

        $this->service->create($this->actor(), $questionId, $this->input());
    }

    public function testADeletedQuestionRefusesNewAnswers(): void
    {
        $questionId = $this->question('deleted');

        $this->expectException(QuestionRejected::class);

        $this->service->create($this->actor(), $questionId, $this->input());
    }

    public function testDeletingTwiceDoesNotDoubleDecrement(): void
    {
        $questionId = $this->question();
        $answer = $this->service->create($this->actor(), $questionId, $this->input());

        $this->service->delete($this->actor(), $answer->id);

        try {
            $this->service->delete($this->actor(), $answer->id);
            self::fail('expected the second delete to be refused');
        } catch (QuestionRejected) {
            self::assertSame(0, $this->store->answerCount($questionId), 'the counter is not decremented twice');
        }
    }

    public function testAnEditStoresARevision(): void
    {
        $questionId = $this->question();
        $answer = $this->service->create($this->actor(), $questionId, $this->input());

        $this->service->edit($this->actor(), $answer->id, $this->input('An edited answer.'));

        $revision = $this->service->latestRevision($answer->id);

        self::assertNotNull($revision);
        self::assertSame('An edited answer.', $revision['blocks'][0]['data']['text']);

        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) AS revisions FROM content_revisions WHERE node_id = ?',
            [$answer->id]
        );

        self::assertNotNull($count);
        self::assertSame(2, (int) $count['revisions']);
    }
}
