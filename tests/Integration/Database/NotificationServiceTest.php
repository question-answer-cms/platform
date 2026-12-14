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
use QuestionAnswer\Modules\Users\BookmarkService;
use QuestionAnswer\Modules\Users\DatabaseNotificationRecipientDirectory;
use QuestionAnswer\Modules\Users\DatabaseNotificationStore;
use QuestionAnswer\Modules\Users\NotificationService;
use QuestionAnswer\Modules\Users\NotificationType;
use QuestionAnswer\Modules\Users\UnsubscribeToken;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;
use QuestionAnswer\Tests\Support\Mail\RecordingMailer;

/**
 * Bookmarks, notifications and preferences against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class NotificationServiceTest extends TestCase
{
    private PdoConnection $connection;

    private DatabaseNotificationStore $store;

    private NotificationService $service;

    private BookmarkService $bookmarks;

    private int $nextId = 3000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run notification tests against a server.');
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

        (new MigrationRunner($this->connection, new PdoTransactionManager($pdo), new MigrationLock($pdo)))
            ->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) VALUES "
            . "(7, 'follower@example.com', 'Follower', 'active', 'de', NOW(6), NOW(6)), "
            . "(8, 'other@example.com', 'Other', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->store = new DatabaseNotificationStore($this->connection);
        $this->bookmarks = new BookmarkService($this->store, new RecordingAuthorizer(['bookmark.create', 'bookmark.delete']));
        $this->service = new NotificationService(
            $this->store,
            new DatabaseNotificationRecipientDirectory($this->connection),
            new RecordingMailer(),
            new UnsubscribeToken('test-secret'),
            'https://example.com',
        );
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function node(string $status = 'published', string $visibility = 'public', string $authorId = '8'): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, NULL, ?, 0, ?, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, 'question', $id, $authorId, $status, $visibility, 'en', 'Body', 'Title', 'q-' . $id],
        );

        return $id;
    }

    public function testABookmarkIsStoredAndListed(): void
    {
        $questionId = $this->node();

        $this->bookmarks->bookmark($this->actor('7'), $questionId);

        self::assertSame([$questionId], $this->bookmarks->bookmarks('7'));
    }

    public function testABookmarkOnHiddenContentIsNotListed(): void
    {
        $questionId = $this->node('moderated');

        // The service refuses to create it; simulate a row that predates the hide.
        $this->store->bookmark('7', $questionId);

        self::assertSame([], $this->bookmarks->bookmarks('7'));
    }

    public function testAnAnswerNotificationIsStoredForBookmarkers(): void
    {
        $questionId = $this->node();
        $this->bookmarks->bookmark($this->actor('7'), $questionId);

        self::assertSame(1, $this->service->notifyAnswer('8', $questionId));

        $inbox = $this->service->inbox('7');

        self::assertCount(1, $inbox);
        self::assertSame(NotificationType::ANSWER, $inbox[0]['type']);
    }

    public function testHiddenContentDropsOutOfTheInbox(): void
    {
        $questionId = $this->node();
        $this->bookmarks->bookmark($this->actor('7'), $questionId);
        $this->service->notifyAnswer('8', $questionId);

        self::assertCount(1, $this->service->inbox('7'));

        $this->connection->execute(
            "UPDATE content_nodes SET status = 'moderated' WHERE id = ?",
            [$questionId]
        );

        self::assertCount(0, $this->service->inbox('7'));
    }

    public function testThePreferenceIsPersistedAndHonoured(): void
    {
        $questionId = $this->node();
        $this->bookmarks->bookmark($this->actor('7'), $questionId);

        $this->service->setPreference($this->actor('7'), NotificationType::ANSWER, false);

        self::assertFalse($this->service->isEnabled('7', NotificationType::ANSWER));
        self::assertSame(0, $this->service->notifyAnswer('8', $questionId), 'an opted-out type is not created');
    }

    public function testAnUnsubscribeTokenDisablesTheTypeInStorage(): void
    {
        $token = (new UnsubscribeToken('test-secret'))->for('7', NotificationType::MENTION);

        self::assertSame(NotificationType::MENTION, $this->service->unsubscribe($token));
        self::assertFalse($this->service->isEnabled('7', NotificationType::MENTION));
        self::assertTrue($this->service->isEnabled('7', NotificationType::ANSWER));
    }

    public function testANotificationCanBeMarkedRead(): void
    {
        $questionId = $this->node();
        $this->bookmarks->bookmark($this->actor('7'), $questionId);
        $this->service->notifyAnswer('8', $questionId);

        $id = $this->service->inbox('7')[0]['id'];

        $this->service->markRead($this->actor('7'), $id);

        self::assertNotNull($this->service->inbox('7')[0]['readAt']);
    }

    public function testTheAcceptedTypeIsStoredForItsAuthor(): void
    {
        $questionId = $this->node();

        self::assertSame(1, $this->service->notifyAccepted('8', $questionId, '7'));

        self::assertSame(NotificationType::ACCEPTED, $this->service->inbox('7')[0]['type']);
    }
}
