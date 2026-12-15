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
use QuestionAnswer\Modules\Users\PrivacyDeletionService;
use QuestionAnswer\Modules\Users\PrivacyExportService;
use QuestionAnswer\Modules\Users\PrivacyRejected;
use QuestionAnswer\Modules\Users\PrivacyRetention;

/**
 * Privacy export and deletion against a real server (SEC-008).
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class PrivacyServiceTest extends TestCase
{
    private PdoConnection $connection;

    private PrivacyExportService $export;

    private PrivacyDeletionService $deletion;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run privacy tests against a server.');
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
            "INSERT INTO users (id, email, display_name, password_hash, status, locale, created_at, updated_at) VALUES "
            . "(42, 'me@example.com', 'Me', 'hash-that-must-not-export', 'active', 'en', NOW(6), NOW(6)), "
            . "(43, 'other@example.com', 'Other', 'other-hash', 'active', 'en', NOW(6), NOW(6)), "
            . "(44, 'other2@example.com', 'Other Two', 'other2-hash', 'active', 'en', NOW(6), NOW(6))"
        );

        // Content: a question authored by 42, an answer by 43, a clarification by 42.
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) "
            . "VALUES (100, 'question', NULL, 100, 0, 42, 'published', 'public', 'en', 'My question body', 'My question', 'my-question', NOW(6), NOW(6)), "
            . "(101, 'answer', 100, 100, 1, 43, 'published', 'public', 'en', 'Other person answer', NULL, NULL, NOW(6), NOW(6)), "
            . "(102, 'clarification', 100, 100, 1, 42, 'published', 'public', 'en', 'My clarification', NULL, NULL, NOW(6), NOW(6))"
        );

        $this->connection->execute(
            "INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES "
            . "(500, 100, '[{\"type\":\"paragraph\",\"data\":{\"text\":\"My question body\"}}]', 42, NOW(6)), "
            . "(501, 100, '[{\"type\":\"paragraph\",\"data\":{\"text\":\"edit by other\"}}]', 44, NOW(6)), "
            . "(502, 101, '[{\"type\":\"paragraph\",\"data\":{\"text\":\"Other person answer\"}}]', 43, NOW(6))"
        );

        // Personal rows for 42 that deletion must purge.
        $this->connection->execute(
            "INSERT INTO sessions (id, user_id, state, created_at, last_seen_at, absolute_expires_at) VALUES "
            . "(UNHEX(SHA2('session-a', 256)), 42, 'authenticated', NOW(6), NOW(6), DATE_ADD(NOW(6), INTERVAL 1 DAY))"
        );
        $this->connection->execute(
            "INSERT INTO tokens (id, token_hash, purpose, user_id, expires_at) VALUES "
            . "(1, UNHEX(SHA2('token-a', 256)), 'verify_email', 42, DATE_ADD(NOW(6), INTERVAL 1 DAY))"
        );
        $this->connection->execute(
            "INSERT INTO mfa_credentials (user_id, secret_envelope, created_at, updated_at) VALUES (42, UNHEX('aa'), NOW(6), NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO votes (id, node_id, user_id, value, created_at, updated_at) VALUES (1, 101, 42, 1, NOW(6), NOW(6)), (2, 100, 43, 1, NOW(6), NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO bookmarks (user_id, question_id, created_at) VALUES (42, 100, NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO notifications (id, user_id, type, node_id, actor_id, created_at) VALUES (1, 42, 'answer', 100, 43, NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO notification_preferences (user_id, type, enabled, updated_at) VALUES (42, 'answer', 0, NOW(6))"
        );

        $this->export = new PrivacyExportService($this->connection);
        $this->deletion = new PrivacyDeletionService($this->connection, $transactions);
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    public function testTheExportContainsOnlyTheRequestingUsersData(): void
    {
        $archive = $this->export->export($this->actor('42'), '42');
        $json = json_encode($archive, JSON_THROW_ON_ERROR);

        self::assertSame('me@example.com', $archive['account']['email']);
        self::assertStringNotContainsString('password_hash', $json, 'a hash is not personal data to export');
        self::assertStringNotContainsString('other@example.com', $json);
        self::assertStringNotContainsString('Other', $json);
        self::assertStringNotContainsString('Other person answer', $json);
        self::assertStringNotContainsString('other-person', $json);

        self::assertCount(2, $archive['content'], 'only nodes authored by 42: the question and the clarification');
        self::assertCount(1, $archive['revisions'], 'only revisions edited by 42');
        self::assertCount(1, $archive['votes'], 'only 42 own votes');
        self::assertCount(1, $archive['bookmarks']);
        self::assertCount(1, $archive['notifications']);
        self::assertCount(1, $archive['notification_preferences']);
    }

    public function testExportingAnotherUsersDataIsRefused(): void
    {
        $this->expectException(PrivacyRejected::class);
        $this->expectExceptionMessage('own data');

        $this->export->export($this->actor('42'), '43');
    }

    public function testAnAnonymousActorCannotExport(): void
    {
        $this->expectException(PrivacyRejected::class);

        $this->export->export(Actor::anonymous(), '42');
    }

    public function testDeletionAnonymisesAuthoredContentAndKeepsTheThreadIntact(): void
    {
        $this->deletion->erase($this->actor('42'), '42');

        $question = $this->connection->fetchOne('SELECT author_id, body_text, title FROM content_nodes WHERE id = 100');
        $clarification = $this->connection->fetchOne('SELECT author_id FROM content_nodes WHERE id = 102');
        $answer = $this->connection->fetchOne('SELECT author_id, parent_id FROM content_nodes WHERE id = 101');

        self::assertNotNull($question);
        self::assertSame('0', (string) $question['author_id'], 'the content stays, attributed to the deleted-user identity');
        self::assertSame('My question body', $question['body_text'], 'content is not deleted');
        self::assertNotNull($clarification);
        self::assertSame('0', (string) $clarification['author_id']);
        self::assertNotNull($answer);
        self::assertSame('43', (string) $answer['author_id'], 'another user answer is untouched');
        self::assertSame('100', (string) $answer['parent_id'], 'the thread still points at its question');

        $editors = $this->connection->fetchAll('SELECT DISTINCT editor_id FROM content_revisions WHERE node_id = 100 ORDER BY editor_id');

        self::assertSame(['0', '44'], array_map(static fn (array $row): string => (string) $row['editor_id'], $editors));
    }

    public function testDeletionPurgesPersonalData(): void
    {
        $this->deletion->erase($this->actor('42'), '42');

        foreach (['sessions', 'tokens', 'mfa_credentials', 'mfa_recovery_codes', 'bookmarks', 'notifications', 'notification_preferences', 'votes', 'role_user'] as $table) {
            $row = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM ' . $table . ' WHERE user_id = ?', ['42']);

            self::assertNotNull($row);
            self::assertSame(0, (int) $row['total'], $table . ' must be emptied for the deleted user');
        }

        $user = $this->connection->fetchOne('SELECT id FROM users WHERE id = ?', ['42']);
        self::assertNull($user, 'the account row is deleted');

        $other = $this->connection->fetchOne(
            "SELECT COUNT(*) AS total FROM votes WHERE user_id = '43'"
        );
        self::assertNotNull($other);
        self::assertSame(1, (int) $other['total'], 'another user data is untouched');

        $ghost = $this->connection->fetchOne("SELECT status, display_name FROM users WHERE id = '0'");
        self::assertNotNull($ghost);
        self::assertSame('disabled', $ghost['status']);
        self::assertSame('Deleted user', $ghost['display_name']);
    }

    public function testDeletionLeavesAnAuditTrail(): void
    {
        $this->deletion->requestDeletion($this->actor('42'), '42');
        $this->deletion->erase($this->actor('42'), '42');

        $actions = $this->connection->fetchAll(
            "SELECT action FROM audit_events WHERE target_id = 42 ORDER BY occurred_at ASC"
        );

        self::assertSame(
            ['privacy.deletion_requested', 'privacy.account_deleted'],
            array_map(static fn (array $row): string => (string) $row['action'], $actions)
        );
    }

    public function testDeletionOfAnotherUsersAccountIsRefused(): void
    {
        $this->expectException(PrivacyRejected::class);
        $this->expectExceptionMessage('own account');

        $this->deletion->erase($this->actor('42'), '43');
    }

    public function testTheRetentionTableDocumentsEveryCategory(): void
    {
        $table = $this->deletion->retentionTable();

        self::assertSame('anonymise', $table['authored_content']['treatment']);
        self::assertSame('delete', $table['account']['treatment']);

        foreach (PrivacyRetention::PURGE_TABLES as $purgeTable) {
            $category = $purgeTable === 'role_user' ? 'role_assignments' : $purgeTable;

            self::assertArrayHasKey($category, $table, $purgeTable . ' has a purge policy');
            self::assertSame('purge', $table[$category]['treatment']);
        }
    }
}
