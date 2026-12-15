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
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Questions\AnswerInput;
use QuestionAnswer\Modules\Questions\ClarificationService;
use QuestionAnswer\Modules\Questions\CommentService;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;
use QuestionAnswer\Modules\Questions\DatabaseModerationStore;
use QuestionAnswer\Modules\Questions\DatabaseQuestionStore;
use QuestionAnswer\Modules\Questions\ModerationService;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\ThreadLoader;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Comments as a type separate from clarifications (QA-005).
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class CommentServiceTest extends TestCase
{
    private PdoConnection $connection;

    private PdoTransactionManager $transactions;

    private CommentService $comments;

    private ClarificationService $clarifications;

    private ModerationService $moderation;

    private int $nextId = 11000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run comment tests against a server.');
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

        $this->transactions = new PdoTransactionManager($pdo);

        (new MigrationRunner($this->connection, $this->transactions, new MigrationLock($pdo)))
            ->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'user@example.com', 'User', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $nodeStore = new DatabaseContentNodeStore($this->connection);
        $nodes = new ContentNodeService($nodeStore, $this->transactions, $bus);
        $questionStore = new DatabaseQuestionStore($this->connection);

        $authorizer = new RecordingAuthorizer(['comment.create', 'clarification.create', 'moderation.hide', 'moderation.restore']);

        $this->comments = new CommentService($nodes, $nodeStore, $questionStore, $authorizer, $this->transactions);
        $this->clarifications = new ClarificationService($nodes, $nodeStore, $questionStore, $authorizer, $this->transactions);
        $this->moderation = new ModerationService(
            $nodes,
            $nodeStore,
            new DatabaseModerationStore($this->connection),
            $authorizer,
            $this->transactions,
            $bus,
        );
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function node(string $type, ?string $parentId, int $depth, string $status = 'published', string $rootId = ''): string
    {
        $id = (string) $this->nextId++;
        $root = $rootId !== '' ? $rootId : ($parentId === null ? $id : $rootId);

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, 42, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, $type, $parentId, $root, $depth, $status, 'public', 'en', 'Body']
        );

        return $id;
    }

    private function question(string $status = 'published'): string
    {
        return $this->node('question', null, 0, $status);
    }

    private function input(string $text): AnswerInput
    {
        return new AnswerInput([new ContentBlock('paragraph', ['text' => $text])]);
    }

    public function testACommentAttachesToAQuestionAndIsItsOwnType(): void
    {
        $questionId = $this->question();
        $clarification = $this->clarifications->clarify($this->actor(), $questionId, $this->input('Need detail?'));

        $comment = $this->comments->create($this->actor(), $questionId, $this->input('Nice question'));

        self::assertSame('comment', $comment->type->value);
        self::assertNotSame($clarification->type->value, $comment->type->value, 'a comment is not a clarification');
        self::assertSame($questionId, $comment->parentId);
        self::assertSame(1, $comment->depth);

        $revision = $this->connection->fetchOne('SELECT id FROM content_revisions WHERE node_id = ?', [$comment->id]);
        self::assertNotNull($revision, 'the comment has its own revision');
    }

    public function testACommentAttachesToAnAnswer(): void
    {
        $questionId = $this->question();
        $answerId = $this->node('answer', $questionId, 1, 'published', $questionId);

        $comment = $this->comments->create($this->actor(), $answerId, $this->input('Good answer'));

        self::assertSame($answerId, $comment->parentId);
        self::assertSame(2, $comment->depth);
        self::assertSame($questionId, $comment->rootId);
    }

    public function testACommentBeneathAClarificationIsRefused(): void
    {
        $questionId = $this->question();
        $clarification = $this->clarifications->clarify($this->actor(), $questionId, $this->input('Clarify?'));

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('question or an answer');

        $this->comments->create($this->actor(), $clarification->id, $this->input('A comment'));
    }

    public function testACommentOnADraftIsRefused(): void
    {
        $questionId = $this->question('draft');

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('not published');

        $this->comments->create($this->actor(), $questionId, $this->input('A comment'));
    }

    public function testAnAnonymousActorCannotComment(): void
    {
        $questionId = $this->question();

        $this->expectException(QuestionRejected::class);

        $this->comments->create(Actor::anonymous(), $questionId, $this->input('A comment'));
    }

    public function testCommentingIsAuthorised(): void
    {
        $questionId = $this->question();
        $nodeStore = new DatabaseContentNodeStore($this->connection);
        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $service = new CommentService(
            new ContentNodeService($nodeStore, $this->transactions, $bus),
            $nodeStore,
            new DatabaseQuestionStore($this->connection),
            new RecordingAuthorizer([]),
            $this->transactions,
        );

        $this->expectException(AuthorizationDenied::class);

        $service->create($this->actor(), $questionId, $this->input('A comment'));
    }

    public function testCommentsNeverCountAsAnswers(): void
    {
        $questionId = $this->question();
        $answerId = $this->node('answer', $questionId, 1, 'published', $questionId);

        // Simulate the counter after one real answer: comments must not move it.
        $this->connection->execute('UPDATE content_nodes SET answer_count = 1 WHERE id = ?', [$questionId]);

        $this->comments->create($this->actor(), $questionId, $this->input('Comment on question'));
        $this->comments->create($this->actor(), $answerId, $this->input('Comment on answer'));

        $question = $this->connection->fetchOne('SELECT answer_count FROM content_nodes WHERE id = ?', [$questionId]);
        self::assertNotNull($question);
        self::assertSame(1, (int) $question['answer_count'], 'comments do not increment the answer count');

        $answers = $this->connection->fetchOne("SELECT COUNT(*) AS total FROM content_nodes WHERE type = 'answer' AND parent_id = ?", [$questionId]);
        self::assertNotNull($answers);
        self::assertSame(1, (int) $answers['total']);

        $thread = (new ThreadLoader($this->connection))->load($questionId);
        $types = array_map(static fn (array $node): string => $node['type'], $thread);

        self::assertContains('comment', $types);
        self::assertSame(1, count(array_filter($types, static fn (string $type): bool => $type === 'answer')));
    }

    public function testAModeratedCommentIsHiddenAndCanBeRestored(): void
    {
        $questionId = $this->question();
        $comment = $this->comments->create($this->actor(), $questionId, $this->input('A comment'));

        $hidden = $this->moderation->hide($this->actor(), $comment->id, 'off-topic');

        self::assertSame('moderated', $hidden->status);

        $reason = $this->connection->fetchOne('SELECT moderation_reason FROM content_nodes WHERE id = ?', [$comment->id]);
        self::assertNotNull($reason);
        self::assertSame('off-topic', $reason['moderation_reason']);

        $loader = new ThreadLoader($this->connection);
        $types = array_map(static fn (array $node): string => $node['type'], $loader->load($questionId));

        self::assertNotContains('comment', $types, 'a hidden comment leaves the public thread');

        $hiddenThread = $loader->load($questionId, includeHidden: true);
        self::assertCount(2, $hiddenThread, 'the question and the hidden comment');
        self::assertContains('comment', array_map(static fn (array $node): string => $node['type'], $hiddenThread));

        $restored = $this->moderation->restore($this->actor(), $comment->id, 'no longer off-topic');

        self::assertSame('published', $restored->status);

        $types = array_map(static fn (array $node): string => $node['type'], $loader->load($questionId));
        self::assertContains('comment', $types);
    }
}
