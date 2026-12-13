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
use QuestionAnswer\Modules\Questions\DatabaseVoteStore;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\VoteService;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Votes and acceptance against a real server: the unique key, the score and replacement.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class VoteServiceTest extends TestCase
{
    private PdoConnection $connection;

    private DatabaseVoteStore $store;

    private VoteService $service;

    private int $nextId = 6000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run vote tests against a server.');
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
            . "(42, 'asker@example.com', 'Asker', 'active', 'en', NOW(6), NOW(6)), "
            . "(7, 'voter@example.com', 'Voter', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $this->store = new DatabaseVoteStore($this->connection);
        $this->service = new VoteService(
            $this->store,
            new RecordingAuthorizer(['vote.cast', 'answer.accept']),
            $transactions,
            $bus,
        );
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function node(string $type = 'question', ?string $parentId = null, string $authorId = '42'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, $type, $parentId, $parentId ?? $id, $parentId === null ? 0 : 1, $authorId, 'published', 'public', 'en', 'Body', 'Title', 'q-' . $id],
        );

        return $id;
    }

    public function testAVoteChangesTheScoreAndIsUniquePerUser(): void
    {
        $answerId = $this->node('answer', $this->node());

        self::assertSame(1, $this->service->vote($this->actor('7'), $answerId, 1));
        self::assertSame(1, $this->service->vote($this->actor('7'), $answerId, 1), 'a duplicate vote is a no-op');

        $count = $this->connection->fetchOne('SELECT COUNT(*) AS votes FROM votes WHERE node_id = ?', [$answerId]);

        self::assertNotNull($count);
        self::assertSame(1, (int) $count['votes'], 'the unique key keeps one row per user');
    }

    public function testTheUniqueKeyRefusesASecondRowEvenIfTheStoreIsBypassed(): void
    {
        $answerId = $this->node('answer', $this->node());

        $this->service->vote($this->actor('7'), $answerId, 1);

        $this->expectException(\PDOException::class);

        $this->connection->execute(
            'INSERT INTO votes (id, node_id, user_id, value, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(6), NOW(6))',
            ['999999', $answerId, '7', -1]
        );
    }

    public function testChangingAVoteMovesTheScoreByTwo(): void
    {
        $answerId = $this->node('answer', $this->node());

        $this->service->vote($this->actor('7'), $answerId, 1);

        self::assertSame(-1, $this->service->vote($this->actor('7'), $answerId, -1));
    }

    public function testASelfVoteIsRefused(): void
    {
        $answerId = $this->node('answer', $this->node(), '42');

        $this->expectException(QuestionRejected::class);

        $this->service->vote($this->actor('42'), $answerId, 1);
    }

    public function testTheAskerAcceptsAndReplacesAnAnswer(): void
    {
        $questionId = $this->node();
        $first = $this->node('answer', $questionId, '7');
        $second = $this->node('answer', $questionId, '7');

        $this->service->accept($this->actor('42'), $questionId, $first);
        self::assertSame($first, $this->service->acceptedAnswer($questionId));

        $this->service->accept($this->actor('42'), $questionId, $second);
        self::assertSame($second, $this->service->acceptedAnswer($questionId));

        $this->service->unaccept($this->actor('42'), $questionId);
        self::assertNull($this->service->acceptedAnswer($questionId));
    }

    public function testDeletingTheAcceptedAnswerClearsTheMark(): void
    {
        $questionId = $this->node();
        $answerId = $this->node('answer', $questionId, '7');

        $this->service->accept($this->actor('42'), $questionId, $answerId);

        // The self-referencing foreign key is ON DELETE SET NULL.
        $this->connection->execute('DELETE FROM content_nodes WHERE id = ?', [$answerId]);

        self::assertNull($this->service->acceptedAnswer($questionId));
    }

    public function testAnotherUserCannotAccept(): void
    {
        $questionId = $this->node();
        $answerId = $this->node('answer', $questionId, '7');

        $this->expectException(QuestionRejected::class);

        $this->service->accept($this->actor('7'), $questionId, $answerId);
    }
}
