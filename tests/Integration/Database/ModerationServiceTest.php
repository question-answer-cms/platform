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
use QuestionAnswer\Modules\Questions\DatabaseModerationStore;
use QuestionAnswer\Modules\Questions\DatabaseQuestionStore;
use QuestionAnswer\Modules\Questions\ModerationService;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\RevisionHistory;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Moderation, verification and revision restore against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class ModerationServiceTest extends TestCase
{
    private PdoConnection $connection;

    private DatabaseModerationStore $moderation;

    private ModerationService $service;

    private RevisionHistory $history;

    private int $nextId = 8000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run moderation tests against a server.');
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
            . "VALUES (42, 'moderator@example.com', 'Moderator', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $nodeStore = new DatabaseContentNodeStore($this->connection);
        $this->moderation = new DatabaseModerationStore($this->connection);
        $questionStore = new DatabaseQuestionStore($this->connection);

        $nodes = new ContentNodeService(
            $nodeStore,
            $transactions,
            $bus,
            new ContentNodeRules(),
            fn (): string => (string) $this->nextId++,
        );

        $authorizer = new RecordingAuthorizer([
            'moderation.hide', 'moderation.restore', 'moderation.lock', 'content.verify', 'revision.restore',
        ]);

        $this->service = new ModerationService($nodes, $nodeStore, $this->moderation, $authorizer, $transactions, $bus);
        $this->history = new RevisionHistory($nodeStore, $questionStore, $authorizer, $transactions, $bus);
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['moderator']);
    }

    private function node(string $status = 'published'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, NULL, ?, 0, 42, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, 'question', $id, $status, 'public', 'en', 'Body', 'A title', 'q-' . $id],
        );

        return $id;
    }

    public function testHidingPersistsTheReason(): void
    {
        $nodeId = $this->node();

        $this->service->hide($this->actor(), $nodeId, 'Off-topic.');

        $row = $this->connection->fetchOne(
            'SELECT status, moderation_reason FROM content_nodes WHERE id = ?',
            [$nodeId]
        );

        self::assertNotNull($row);
        self::assertSame('moderated', $row['status']);
        self::assertSame('Off-topic.', $row['moderation_reason']);
    }

    public function testRestoringClearsTheHiddenStatusAndRecordsTheNewReason(): void
    {
        $nodeId = $this->node();
        $this->service->hide($this->actor(), $nodeId, 'Off-topic.');
        $this->service->restore($this->actor(), $nodeId, 'Appeal upheld.');

        $row = $this->connection->fetchOne(
            'SELECT status, moderation_reason FROM content_nodes WHERE id = ?',
            [$nodeId]
        );

        self::assertNotNull($row);
        self::assertSame('published', $row['status']);
        self::assertSame('Appeal upheld.', $row['moderation_reason']);
    }

    public function testLockingSetsAndClearsTheTimestamp(): void
    {
        $nodeId = $this->node();

        $this->service->lock($this->actor(), $nodeId, 'Dispute in progress.');
        self::assertTrue($this->service->isLocked($nodeId));

        $this->service->unlock($this->actor(), $nodeId);
        self::assertFalse($this->service->isLocked($nodeId));
    }

    public function testTheVerificationGateIsPersisted(): void
    {
        $nodeId = $this->node('draft');

        try {
            $this->service->assertVerified($nodeId);
            self::fail('an unverified node must not pass the gate');
        } catch (QuestionRejected) {
            $before = $this->moderation->metadata($nodeId);

            self::assertNotNull($before);
            self::assertSame('unverified', $before['verification']);
        }

        $this->service->verify($this->actor(), $nodeId);
        $this->service->assertVerified($nodeId);

        $after = $this->moderation->metadata($nodeId);

        self::assertNotNull($after);
        self::assertSame('verified', $after['verification']);
    }

    public function testRestoringARevisionAppendsOne(): void
    {
        $nodeId = $this->node();
        $questionStore = new DatabaseQuestionStore($this->connection);

        $firstId = $questionStore->addRevision($nodeId, [new ContentBlock('paragraph', ['text' => 'First version.'])], '42');
        $questionStore->addRevision($nodeId, [new ContentBlock('paragraph', ['text' => 'Second version.'])], '42');

        $this->history->restore($this->actor(), $nodeId, $firstId);

        $latest = $this->history->latest($nodeId);

        self::assertNotNull($latest);
        self::assertSame('First version.', $latest['blocks'][0]['data']['text']);

        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) AS revisions FROM content_revisions WHERE node_id = ?',
            [$nodeId]
        );

        self::assertNotNull($count);
        self::assertSame(3, (int) $count['revisions']);
    }

    public function testAnUnknownRevisionIsRefused(): void
    {
        $nodeId = $this->node();

        $this->expectException(QuestionRejected::class);

        $this->history->restore($this->actor(), $nodeId, 'missing');
    }
}
