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
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Questions\AnswerInput;
use QuestionAnswer\Modules\Questions\ClarificationService;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\ContentNodeStore;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;
use QuestionAnswer\Modules\Questions\DatabaseQuestionStore;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\ThreadLoader;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Nested clarifications and replies against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class NestedThreadTest extends TestCase
{
    private PdoConnection $connection;

    private ContentNodeStore $nodeStore;

    private ClarificationService $service;

    private ThreadLoader $loader;

    private int $nextId = 7000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run nested-thread tests against a server.');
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
            . "VALUES (42, 'asker@example.com', 'Asker', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $this->nodeStore = new DatabaseContentNodeStore($this->connection);
        $nodes = new ContentNodeService($this->nodeStore, $transactions, $bus);

        $this->service = new ClarificationService(
            $nodes,
            $this->nodeStore,
            new DatabaseQuestionStore($this->connection),
            new RecordingAuthorizer(['clarification.create', 'reply.create']),
            $transactions,
        );

        $this->loader = new ThreadLoader($this->connection);
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function question(string $status = 'published'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) '
            . "VALUES (?, 'question', NULL, ?, 0, 42, ?, 'public', 'en', 'Question body', NOW(6), NOW(6))",
            [$id, $id, $status]
        );

        return $id;
    }

    private function input(string $text): AnswerInput
    {
        return new AnswerInput([new ContentBlock('paragraph', ['text' => $text])]);
    }

    public function testAClarificationAttachesToAQuestion(): void
    {
        $questionId = $this->question();

        $node = $this->service->clarify($this->actor(), $questionId, $this->input('What do you mean?'));

        self::assertSame('clarification', $node->type->value);
        self::assertSame($questionId, $node->parentId);
        self::assertSame($questionId, $node->rootId);
        self::assertSame(1, $node->depth);
    }

    public function testAReplyAttachesToAClarification(): void
    {
        $questionId = $this->question();
        $clarification = $this->service->clarify($this->actor(), $questionId, $this->input('Clarify?'));

        $reply = $this->service->reply($this->actor(), $clarification->id, $this->input('Here is the detail.'));

        self::assertSame('reply', $reply->type->value);
        self::assertSame($clarification->id, $reply->parentId);
        self::assertSame($questionId, $reply->rootId);
        self::assertSame(2, $reply->depth);
    }

    public function testAReplyBeneathAQuestionIsRefused(): void
    {
        $questionId = $this->question();

        $this->expectException(QuestionRejected::class);

        $this->service->reply($this->actor(), $questionId, $this->input('Not a clarification'));
    }

    public function testAClarificationBeneathAClarificationIsRefused(): void
    {
        $questionId = $this->question();
        $clarification = $this->service->clarify($this->actor(), $questionId, $this->input('Clarify?'));

        $this->expectException(QuestionRejected::class);

        $this->service->clarify($this->actor(), $clarification->id, $this->input('Nested clarification'));
    }

    public function testAClarificationOnADraftIsRefused(): void
    {
        $questionId = $this->question('draft');

        $this->expectException(QuestionRejected::class);

        $this->service->clarify($this->actor(), $questionId, $this->input('Clarify?'));
    }

    public function testAWholeThreadLoadsInTwoQueriesForTwoHundredNodes(): void
    {
        $rootId = $this->question();

        // 199 more nodes in the thread, seeded in one statement.
        $rows = [];
        $params = [];
        $base = $this->nextId;
        $this->nextId += 199;

        for ($i = 0; $i < 199; $i++) {
            $id = (string) ($base + $i);
            $parent = $i < 100 ? $rootId : (string) ($base + $i - 100);
            $type = $i < 100 ? 'clarification' : 'reply';
            $depth = $i < 100 ? 1 : 2;
            $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))';
            $params[] = $id;
            $params[] = $type;
            $params[] = $parent;
            $params[] = $rootId;
            $params[] = $depth;
        }

        $placeholders = implode(',', $rows);
        $sql = 'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) VALUES '
            . $placeholders;

        // author_id=42, status=published, visibility=public, locale=en, body_text='Body' are the same for all.
        $sql = str_replace('(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))', "(?, ?, ?, ?, ?, 42, 'published', 'public', 'en', 'Body', NOW(6), NOW(6))", $sql);

        $this->connection->execute($sql, $params);

        $counting = new class ($this->connection) implements Connection {
            public int $calls = 0;

            public function __construct(private readonly PdoConnection $inner)
            {
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                $this->calls++;

                return $this->inner->fetchAll($sql, $params);
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                $this->calls++;

                return $this->inner->fetchOne($sql, $params);
            }

            public function execute(string $sql, array $params = []): int
            {
                $this->calls++;

                return $this->inner->execute($sql, $params);
            }

            public function lastInsertId(): string
            {
                $this->calls++;

                return $this->inner->lastInsertId();
            }
        };

        $nodes = (new ThreadLoader($counting))->load($rootId);

        self::assertCount(200, $nodes);
        self::assertSame(2, $counting->calls, 'one query for the nodes and one batched query for the authors');
        self::assertSame('Asker', $nodes[0]['authorName']);
        self::assertSame(
            ['question', 'clarification', 'reply'],
            array_values(array_unique(array_map(static fn (array $node): string => $node['type'], $nodes)))
        );
    }

    public function testHiddenNodesAreExcludedUnlessRequested(): void
    {
        $questionId = $this->question();
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) "
            . "VALUES ('8801', 'clarification', ?, ?, 1, 42, 'moderated', 'public', 'en', 'Hidden', NOW(6), NOW(6))",
            [$questionId, $questionId]
        );

        self::assertCount(1, $this->loader->load($questionId), 'a moderated node is not in the public thread');
        self::assertCount(2, $this->loader->load($questionId, includeHidden: true));
    }
}
