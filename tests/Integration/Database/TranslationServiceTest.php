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
use QuestionAnswer\Core\Database\Migrations\CreateTranslationGroups;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\TranslationService;

/**
 * Translation groups and stale detection against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class TranslationServiceTest extends TestCase
{
    private PdoConnection $connection;

    private TranslationService $service;

    private int $nextId = 5000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run translation tests against a server.');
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
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'author@example.com', 'Author', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->service = new TranslationService($this->connection, new PdoTransactionManager($pdo));
    }

    private function node(string $locale, string $body): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . "VALUES (?, 'question', NULL, ?, 0, 42, 'published', 'public', ?, ?, 'Title', ?, NOW(6), NOW(6))",
            [$id, $id, $locale, $body, 'q-' . $id]
        );

        $this->connection->execute(
            "INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES (?, ?, ?, 42, NOW(6))",
            [(string) (700000 + (int) $id), $id, json_encode([['type' => 'paragraph', 'data' => ['text' => $body]]])]
        );

        return $id;
    }

    private function addRevision(string $nodeId, string $text): void
    {
        $this->connection->execute(
            "INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES (?, ?, ?, 42, DATE_ADD(NOW(6), INTERVAL 1 SECOND))",
            [(string) random_int(800000, 899999), $nodeId, json_encode([['type' => 'paragraph', 'data' => ['text' => $text]]])]
        );
    }

    public function testAGroupLinksPerLocaleRecordsThatKeepTheirOwnRevisions(): void
    {
        $source = $this->node('en', 'English body');
        $french = $this->node('fr', 'Corps francais');

        $groupId = $this->service->createGroup($source);
        $this->service->addTranslation($groupId, $french);

        $links = $this->connection->fetchAll(
            'SELECT locale, group_id FROM translation_links WHERE group_id = ? ORDER BY locale',
            [hex2bin($groupId)]
        );

        self::assertCount(2, $links);
        self::assertSame(['en', 'fr'], array_map(static fn (array $row): string => (string) $row['locale'], $links));

        // Each record has its own revision chain: the source has one revision, the translation has one,
        // and they are different rows pointing at different nodes.
        $chains = $this->connection->fetchAll(
            'SELECT node_id, COUNT(*) AS total FROM content_revisions WHERE node_id IN (?, ?) GROUP BY node_id ORDER BY node_id',
            [$source, $french]
        );

        self::assertCount(2, $chains);
        self::assertSame(1, (int) $chains[0]['total']);
        self::assertSame(1, (int) $chains[1]['total']);
        self::assertNotSame((string) $chains[0]['node_id'], (string) $chains[1]['node_id']);

        $groupOnNode = $this->connection->fetchOne('SELECT translation_group_id FROM content_nodes WHERE id = ?', [$french]);

        self::assertNotNull($groupOnNode);
        self::assertSame($groupId, bin2hex((string) $groupOnNode['translation_group_id']));
    }

    public function testEditingTheSourceMarksTheDependentStaleByRevisionHash(): void
    {
        $source = $this->node('en', 'English body');
        $french = $this->node('fr', 'Corps francais');

        $groupId = $this->service->createGroup($source);
        $this->service->addTranslation($groupId, $french);

        self::assertFalse($this->service->status($french)['stale']);

        $this->addRevision($source, 'English body, edited');

        self::assertSame(1, $this->service->editSource($source));

        $status = $this->service->status($french);
        self::assertTrue($status['stale']);
        self::assertNotSame($status['recordedSourceHash'], $status['currentSourceHash']);
    }

    public function testEditingWithoutChangingTheBodyDoesNotMarkDependentsStale(): void
    {
        $source = $this->node('en', 'English body');
        $french = $this->node('fr', 'Corps francais');

        $groupId = $this->service->createGroup($source);
        $this->service->addTranslation($groupId, $french);

        // A new revision with the same blocks has the same hash, so nothing is stale.
        $this->addRevision($source, 'English body');

        self::assertSame(0, $this->service->editSource($source));
        self::assertFalse($this->service->status($french)['stale']);
    }

    public function testMarkingTheTranslationCurrentClearsStale(): void
    {
        $source = $this->node('en', 'English body');
        $french = $this->node('fr', 'Corps francais');

        $groupId = $this->service->createGroup($source);
        $this->service->addTranslation($groupId, $french);

        $this->addRevision($source, 'English body, edited');
        $this->service->editSource($source);
        self::assertTrue($this->service->status($french)['stale']);

        $this->service->markTranslated($french);

        $status = $this->service->status($french);
        self::assertFalse($status['stale']);
        self::assertSame($status['recordedSourceHash'], $status['currentSourceHash']);
    }

    public function testEditingATranslationDoesNotAffectTheSourceOrSiblings(): void
    {
        $source = $this->node('en', 'English body');
        $french = $this->node('fr', 'Corps francais');
        $german = $this->node('de', 'Deutscher Text');

        $groupId = $this->service->createGroup($source);
        $this->service->addTranslation($groupId, $french);
        $this->service->addTranslation($groupId, $german);

        $this->addRevision($french, 'Corps francais, edite');

        // The translation's own revision chain moves; the source's staleness rule is not involved.
        self::assertFalse($this->service->status($source)['stale']);
        self::assertFalse($this->service->status($german)['stale']);
    }

    public function testASecondRecordForTheSameLocaleIsRefused(): void
    {
        $source = $this->node('en', 'English body');
        $french = $this->node('fr', 'Corps francais');
        $anotherFrench = $this->node('fr', 'Autre corps');

        $groupId = $this->service->createGroup($source);
        $this->service->addTranslation($groupId, $french);

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('already has a record for this locale');

        $this->service->addTranslation($groupId, $anotherFrench);
    }

    public function testANodeCannotJoinTwoGroups(): void
    {
        $source = $this->node('en', 'English body');
        $other = $this->node('en', 'Other body');

        $groupId = $this->service->createGroup($source);

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('already belongs');

        $this->service->addTranslation($groupId, $source);
    }

    public function testMarkingANonTranslationIsRefused(): void
    {
        $source = $this->node('en', 'English body');
        $this->service->createGroup($source);

        $this->expectException(QuestionRejected::class);

        $this->service->markTranslated($source);
    }

    public function testTheMigrationIsReversibleByDroppingItsTables(): void
    {
        $migration = new CreateTranslationGroups();

        $migration->down($this->connection);

        $count = $this->connection->fetchOne(
            "SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('translation_groups', 'translation_links')"
        );

        self::assertNotNull($count);
        self::assertSame(0, (int) $count['total']);

        $migration->up($this->connection);

        $count = $this->connection->fetchOne(
            "SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('translation_groups', 'translation_links')"
        );

        self::assertNotNull($count);
        self::assertSame(2, (int) $count['total']);
    }
}
