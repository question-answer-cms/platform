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
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Questions\DuplicateService;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\RelatedQuestions;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Related questions and duplicate redirects against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class RelatedDuplicateTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private RelatedQuestions $related;

    private DuplicateService $duplicates;

    private int $nextId = 9000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run related-question tests against a server.');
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
            . "VALUES (42, 'asker@example.com', 'Asker', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->related = new RelatedQuestions($this->connection);
        $this->duplicates = new DuplicateService(
            $this->connection,
            new RecordingAuthorizer(['question.duplicate']),
            $transactions,
        );
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['moderator']);
    }

    /**
     * @param list<string> $topics
     */
    private function question(string $title, string $body, array $topics = [], string $status = 'published', string $visibility = 'public'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, NULL, ?, 0, 42, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, 'question', $id, $status, $visibility, 'en', $body, $title, 'q-' . $id]
        );

        foreach ($topics as $topic) {
            $this->connection->execute(
                'INSERT INTO question_topics (topic_id, question_id, created_at) VALUES (?, ?, NOW(6))',
                [$topic, $id]
            );
        }

        return $id;
    }

    private function topic(string $slug): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            "INSERT INTO topics (id, locale, slug, name, created_at, updated_at) VALUES (?, 'en', ?, ?, NOW(6), NOW(6))",
            [$id, $slug, $slug]
        );

        return $id;
    }

    public function testRelatedQuestionsAreOrderedDeterministically(): void
    {
        $php = $this->topic('php');
        $mysql = $this->topic('mysql');

        $source = $this->question('PHP MySQL tutorial', 'Learning php and mysql basics', [$php, $mysql]);
        $twoTopics = $this->question('More php mysql', 'php mysql advanced', [$php, $mysql]);
        $oneTopic = $this->question('Only php', 'php language', [$php]);
        $similar = $this->question('Other mysql', 'mysql indexing', []);

        $first = $this->related->forQuestion($source);
        $second = $this->related->forQuestion($source);

        self::assertSame($first, $second, 'the order must not change between calls');

        self::assertSame([$twoTopics, $oneTopic, $similar], array_map(static fn (array $row): string => $row['id'], $first));
        self::assertSame(2, $first[0]['sharedTopics']);
        self::assertSame(1, $first[1]['sharedTopics']);
    }

    public function testTheQuestionIsNotRelatedToItself(): void
    {
        $source = $this->question('Unique title', 'unique body');

        self::assertSame([], $this->related->forQuestion($source));
    }

    public function testPrivateAndHiddenQuestionsNeverAppear(): void
    {
        $php = $this->topic('php');

        $source = $this->question('PHP basics', 'php basics', [$php]);
        $public = $this->question('PHP advanced', 'php advanced', [$php]);
        $private = $this->question('PHP private', 'php private', [$php], 'published', 'private');
        $unlisted = $this->question('PHP unlisted', 'php unlisted', [$php], 'published', 'unlisted');
        $moderated = $this->question('PHP moderated', 'php moderated', [$php], 'moderated', 'public');

        $ids = array_map(static fn (array $row): string => $row['id'], $this->related->forQuestion($source));

        self::assertSame([$public], $ids);
        self::assertNotContains($private, $ids);
        self::assertNotContains($unlisted, $ids);
        self::assertNotContains($moderated, $ids);
    }

    public function testAModeratorMarksADuplicateAndItRedirectsWith301(): void
    {
        $original = $this->question('Original question', 'the original body');
        $duplicate = $this->question('Same question asked again', 'the duplicate body');

        $this->duplicates->markDuplicate($this->actor(), $duplicate, $original);

        self::assertSame(['status' => 301, 'targetId' => $original], $this->duplicates->redirectFor($duplicate));
    }

    public function testAChainOfDuplicatesRedirectsToTheFinalOriginal(): void
    {
        $original = $this->question('The original', 'original body');
        $middle = $this->question('Middle duplicate', 'middle body');
        $last = $this->question('Last duplicate', 'last body');

        $this->duplicates->markDuplicate($this->actor(), $middle, $original);
        $this->duplicates->markDuplicate($this->actor(), $last, $middle);

        self::assertSame(['status' => 301, 'targetId' => $original], $this->duplicates->redirectFor($last));
    }

    public function testACycleIsRefused(): void
    {
        $first = $this->question('First question', 'first body');
        $second = $this->question('Second question', 'second body');

        $this->duplicates->markDuplicate($this->actor(), $second, $first);

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('loop');

        $this->duplicates->markDuplicate($this->actor(), $first, $second);
    }

    public function testAQuestionCannotBeItsOwnDuplicate(): void
    {
        $id = $this->question('Self question', 'self body');

        $this->expectException(QuestionRejected::class);

        $this->duplicates->markDuplicate($this->actor(), $id, $id);
    }

    public function testAModeratorOnlyCanMarkADuplicate(): void
    {
        $original = $this->question('Original question', 'original body');
        $duplicate = $this->question('Duplicate question', 'duplicate body');

        $service = new DuplicateService(
            $this->connection,
            new RecordingAuthorizer([]),
            new PdoTransactionManager($this->pdo),
        );

        $this->expectException(AuthorizationDenied::class);

        $service->markDuplicate($this->actor(), $duplicate, $original);
    }

    public function testTheDuplicateRedirectIsRemovedWhenTheOriginalIsHidden(): void
    {
        $original = $this->question('Original question', 'original body');
        $duplicate = $this->question('Duplicate question', 'duplicate body');

        $this->duplicates->markDuplicate($this->actor(), $duplicate, $original);
        $this->connection->execute("UPDATE content_nodes SET status = 'moderated' WHERE id = ?", [$original]);

        self::assertNull($this->duplicates->redirectFor($duplicate), 'never redirect to a hidden page');
    }

    public function testClearingTheDuplicateStopsTheRedirect(): void
    {
        $original = $this->question('Original question', 'original body');
        $duplicate = $this->question('Duplicate question', 'duplicate body');

        $this->duplicates->markDuplicate($this->actor(), $duplicate, $original);
        $this->duplicates->clearDuplicate($this->actor(), $duplicate);

        self::assertNull($this->duplicates->redirectFor($duplicate));
    }

    public function testTheOriginalMustBePubliclyVisible(): void
    {
        $original = $this->question('Original question', 'original body', [], 'published', 'private');
        $duplicate = $this->question('Duplicate question', 'duplicate body');

        $this->expectException(QuestionRejected::class);

        $this->duplicates->markDuplicate($this->actor(), $duplicate, $original);
    }
}
