<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Questions\ContentExport;
use QuestionAnswer\Modules\Questions\ContentImport;
use QuestionAnswer\Modules\Questions\LifecycleService;
use QuestionAnswer\Modules\Questions\LifecycleSettings;
use QuestionAnswer\Modules\Questions\QuestionRejected;

/**
 * Export, import and lifecycle against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class ContentImportTest extends TestCase
{
    private PdoConnection $connection;

    private ContentExport $export;

    private ContentImport $import;

    private LifecycleService $lifecycle;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run import tests against a server.');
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

        $this->export = new ContentExport($this->connection);
        $this->import = new ContentImport($this->connection, $transactions);
        $this->lifecycle = new LifecycleService($this->connection, $transactions);
    }

    private function seedQuestion(): void
    {
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) "
            . "VALUES (100, 'question', NULL, 100, 0, 42, 'published', 'public', 'en', 'Question body', 'A title', 'a-title', NOW(6), NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) "
            . "VALUES (101, 'answer', 100, 100, 1, 42, 'published', 'public', 'en', 'Answer body', NOW(6), NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES "
            . "(500, 100, '[{\"type\":\"paragraph\",\"data\":{\"text\":\"Question body\"}}]', 42, NOW(6)), "
            . "(501, 101, '[{\"type\":\"paragraph\",\"data\":{\"text\":\"Answer body\"}}]', 42, NOW(6))"
        );
        $this->connection->execute(
            "INSERT INTO topics (id, locale, slug, name, description, created_at, updated_at) "
            . "VALUES (900, 'en', 'topic-slug', 'Topic name', NULL, NOW(6), NOW(6))"
        );
    }

    public function testARoundTripRecreatesTheContent(): void
    {
        $this->seedQuestion();

        $document = $this->export->export();

        // Remove everything, then import the document into the empty installation.
        $this->connection->execute('DELETE FROM content_revisions');
        // Children first: the parent foreign key is RESTRICT.
        $this->connection->execute('DELETE FROM content_nodes WHERE parent_id IS NOT NULL');
        $this->connection->execute('DELETE FROM content_nodes');
        $this->connection->execute('DELETE FROM topics');

        $result = $this->import->import($document);

        self::assertGreaterThan(0, $result['created']);
        self::assertSame(0, $result['skipped']);

        $counts = $this->connection->fetchOne(
            "SELECT (SELECT COUNT(*) FROM content_nodes) AS nodes, (SELECT COUNT(*) FROM content_revisions) AS revisions, (SELECT COUNT(*) FROM topics) AS topics"
        );

        self::assertNotNull($counts);
        self::assertSame(2, (int) $counts['nodes']);
        self::assertSame(2, (int) $counts['revisions']);
        self::assertSame(1, (int) $counts['topics']);

        $answer = $this->connection->fetchOne(
            "SELECT parent_id, root_id, depth FROM content_nodes WHERE type = 'answer'"
        );

        self::assertNotNull($answer);
        self::assertSame(1, (int) $answer['depth']);
        self::assertNotNull($answer['parent_id']);
        self::assertSame((string) $answer['parent_id'], (string) $answer['root_id']);
    }

    public function testReimportingTheSameDocumentCreatesNothing(): void
    {
        $this->seedQuestion();
        $document = $this->export->export();

        $this->connection->execute('DELETE FROM content_revisions');
        // Children first: the parent foreign key is RESTRICT.
        $this->connection->execute('DELETE FROM content_nodes WHERE parent_id IS NOT NULL');
        $this->connection->execute('DELETE FROM content_nodes');
        $this->connection->execute('DELETE FROM topics');

        $first = $this->import->import($document);
        $second = $this->import->import($document);

        self::assertGreaterThan(0, $first['created']);
        self::assertSame(0, $second['created']);
        self::assertGreaterThan(0, $second['skipped']);

        $nodes = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM content_nodes');

        self::assertNotNull($nodes);
        self::assertSame(2, (int) $nodes['total']);
    }

    public function testMalformedInputIsRefusedBeforeWritingAnything(): void
    {
        $document = [
            'version' => 1,
            'topics' => [['external_id' => 'topic:1', 'locale' => 'en', 'slug' => 'ok', 'name' => 'Fine']],
            'questions' => [[
                'external_id' => 'node:1',
                'type' => 'question',
                'parent_external_id' => null,
                'depth' => 0,
                'author_id' => '42',
                'status' => 'published',
                'visibility' => 'public',
                'locale' => 'en',
                'title' => 'T',
                'slug' => 's',
                'body_text' => 'Body',
                'revisions' => [],
            ]],
        ];

        // Break the second record's parent reference.
        $document['questions'][] = [
            'external_id' => 'node:2',
            'type' => 'answer',
            'parent_external_id' => 'node:missing',
            'depth' => 1,
            'author_id' => '42',
            'status' => 'published',
            'visibility' => 'public',
            'locale' => 'en',
            'body_text' => 'Body',
            'revisions' => [],
        ];

        $errors = $this->import->validate($document);

        self::assertNotSame([], $errors);

        try {
            $this->import->import($document);
            self::fail('expected the import to be refused');
        } catch (QuestionRejected) {
            $topics = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM topics');

            self::assertNotNull($topics);
            self::assertSame(0, (int) $topics['total'], 'nothing is written when validation fails');
        }
    }

    public function testAnUnsupportedVersionIsRefused(): void
    {
        $errors = $this->import->validate(['version' => 99, 'topics' => [], 'questions' => []]);

        self::assertSame(['the document version is not supported'], $errors);
    }

    public function testArchivingHidesOldPublishedContent(): void
    {
        $this->seedQuestion();
        $this->connection->execute(
            "UPDATE content_nodes SET updated_at = '2020-01-01 00:00:00'"
        );

        $archived = $this->lifecycle->archive(new LifecycleSettings(archiveAfterDays: 30, purgeAfterDays: 365));

        self::assertSame(2, $archived);

        $status = $this->connection->fetchOne("SELECT status, moderation_reason FROM content_nodes WHERE id = 100");

        self::assertNotNull($status);
        self::assertSame('moderated', $status['status']);
        self::assertSame('archived', $status['moderation_reason']);
    }

    public function testPurgingMarksOldModeratedContentDeleted(): void
    {
        $this->seedQuestion();
        $this->connection->execute(
            "UPDATE content_nodes SET status = 'moderated', updated_at = '2019-01-01 00:00:00' WHERE id = 100"
        );

        $purged = $this->lifecycle->purge(new LifecycleSettings(archiveAfterDays: 30, purgeAfterDays: 365));

        self::assertSame(1, $purged);

        $row = $this->connection->fetchOne('SELECT status, deleted_at FROM content_nodes WHERE id = 100');

        self::assertNotNull($row);
        self::assertSame('deleted', $row['status']);
        self::assertNotNull($row['deleted_at']);
    }

    public function testAZeroThresholdDisablesTheOperation(): void
    {
        $this->seedQuestion();

        self::assertSame(0, $this->lifecycle->archive(new LifecycleSettings(archiveAfterDays: 0, purgeAfterDays: 0)));
        self::assertSame(0, $this->lifecycle->purge(new LifecycleSettings(archiveAfterDays: 0, purgeAfterDays: 0)));
    }

    public function testPurgeCannotPrecedeArchiveInTheSettings(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new LifecycleSettings(archiveAfterDays: 365, purgeAfterDays: 30);
    }
}
