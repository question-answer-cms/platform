<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;

/**
 * The schema, applied and reversed on a real MySQL 8.4 or MariaDB 10.11 server.
 *
 * These tests need a server, which CI does not start, so they skip unless `QA_DB_DSN` is set:
 *
 * ```
 * docker run --rm -e MYSQL_ROOT_PASSWORD=qa -e MYSQL_DATABASE=qa -p 3307:3306 mysql:8.4
 * QA_DB_DSN='mysql:host=127.0.0.1;port=3307;dbname=qa' QA_DB_USER=root QA_DB_PASSWORD=qa \
 *   php vendor/bin/phpunit --group database
 * ```
 *
 * The engine is asserted in the failure output, so a run recorded in a pull request says
 * which server it ran against rather than "the database".
 */
#[Group('database')]
final class SchemaTest extends TestCase
{
    private ?PDO $pdo = null;

    /**
     * @var list<Migration>
     */
    private array $migrations = [];

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run schema tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        $this->migrations = array_map(static fn (string $class): Migration => new $class(), $classes);

        $this->dropEverything();
    }

    protected function tearDown(): void
    {
        $this->dropEverything();
    }

    private function dropEverything(): void
    {
        $pdo = $this->pdo;

        if (!$pdo instanceof PDO) {
            return;
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($this->tableNames() as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        $statement = $this->requirePdo()->query(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
        );

        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        $names = [];

        foreach ($rows as $row) {
            if (is_string($row)) {
                $names[] = $row;
            }
        }

        return $names;
    }

    private function engine(): string
    {
        $version = (string) $this->pdo?->getAttribute(PDO::ATTR_SERVER_VERSION);

        return str_contains(strtolower($version), 'mariadb') ? 'MariaDB ' . $version : 'MySQL ' . $version;
    }

    private function runner(): MigrationRunner
    {
        $pdo = $this->requirePdo();

        return new MigrationRunner(
            new PdoConnection($pdo),
            new PdoTransactionManager($pdo),
            new MigrationLock($pdo),
        );
    }

    private function requirePdo(): PDO
    {
        self::assertInstanceOf(PDO::class, $this->pdo);

        return $this->pdo;
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        $tables = $this->tableNames();
        sort($tables);

        return $tables;
    }

    /**
     * @return list<string>
     */
    private function indexesOn(string $table): array
    {
        $statement = $this->requirePdo()->prepare(
            'SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $statement->execute([$table]);

        $names = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }

    public function testEveryTableInTheDataModelIsCreated(): void
    {
        $this->runner()->up($this->migrations);

        self::assertSame(
            [
                'audit_events',
                'bookmarks',
                'citations',
                'collection_questions',
                'collections',
                'content_nodes',
                'content_revisions',
                'csrf_tokens',
                'import_records',
                'jobs',
                'mfa_credentials',
                'mfa_recovery_codes',
                'notification_preferences',
                'notifications',
                'permissions',
                'question_topics',
                'rate_limits',
                'role_permission',
                'role_user',
                'roles',
                'schema_migration_lock',
                'schema_migrations',
                'sessions',
                'settings',
                'tokens',
                'topics',
                'translation_groups',
                'translation_links',
                'users',
                'votes',
            ],
            $this->tables(),
            'engine: ' . $this->engine()
        );
    }

    public function testTheContentNodeIndexPlanExists(): void
    {
        $this->runner()->up($this->migrations);

        self::assertSame(
            [
                'PRIMARY',
                'content_nodes_accepted_answer_fk',
                'content_nodes_author',
                'content_nodes_canonical_answer_fk',
                // InnoDB creates an index for a foreign-key column that has none of its own.
                'content_nodes_current_revision_fk',
                'content_nodes_duplicate_of_fk',
                'content_nodes_fulltext',
                'content_nodes_list',
                'content_nodes_locale_slug',
                'content_nodes_parent',
                'content_nodes_public',
                'content_nodes_thread',
                'content_nodes_translation',
            ],
            $this->indexesOn('content_nodes'),
            'engine: ' . $this->engine()
        );
    }

    public function testTheJobsAndAuditIndexesExist(): void
    {
        $this->runner()->up($this->migrations);

        self::assertSame(
            ['PRIMARY', 'jobs_dedupe', 'jobs_dequeue', 'jobs_type'],
            $this->indexesOn('jobs'),
            'jobs_type is added by 0014 for the CORE-013 queue; engine: ' . $this->engine()
        );
        self::assertSame(
            ['PRIMARY', 'audit_events_actor_fk', 'audit_events_retention', 'audit_events_target'],
            $this->indexesOn('audit_events')
        );
        self::assertSame(['PRIMARY', 'tokens_hash_unique', 'tokens_user_purpose'], $this->indexesOn('tokens'));
    }

    public function testAFiveHundredNodeThreadLoadsThroughTheThreadIndex(): void
    {
        $this->runner()->up($this->migrations);

        $pdo = $this->requirePdo();
        $pdo->exec("INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (1, 'author@example.com', 'Author', 'active', 'en', NOW(6), NOW(6))");

        $insert = $pdo->prepare(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, NOW(6), NOW(6))'
        );

        $pdo->beginTransaction();

        // The root question, then 499 nodes under it: a 500-node thread.
        $insert->execute([1, 'question', null, 1, 0, 'published', 'public', 'en', 'root']);

        for ($id = 2; $id <= 500; $id++) {
            $insert->execute([$id, 'answer', 1, 1, 1, 'published', 'public', 'en', 'answer ' . $id]);
        }

        $pdo->commit();

        $explain = $pdo->prepare('EXPLAIN SELECT id FROM content_nodes WHERE root_id = ? ORDER BY depth, id');
        $explain->execute([1]);

        $rows = $explain->fetchAll(PDO::FETCH_ASSOC);

        self::assertNotEmpty($rows, 'engine: ' . $this->engine());

        $plan = $rows[0];
        $key = $plan['key'] ?? $plan['KEY'] ?? null;
        $extra = (string) ($plan['Extra'] ?? $plan['extra'] ?? '');

        self::assertSame('content_nodes_thread', $key, 'the thread index must serve the load; engine: ' . $this->engine());
        self::assertStringNotContainsString('Using filesort', $extra, 'the index order must already match the ORDER BY');
    }

    public function testACheckConstraintRejectsAnUnknownNodeType(): void
    {
        $this->runner()->up($this->migrations);

        $pdo = $this->requirePdo();
        $pdo->exec("INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (1, 'author@example.com', 'Author', 'active', 'en', NOW(6), NOW(6))");

        $this->expectException(PDOException::class);

        $pdo->exec("INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) "
            . "VALUES (1, 'bogus', NULL, 1, 0, 1, 'published', 'public', 'en', 'x', NOW(6), NOW(6))");
    }

    public function testAForeignKeyRejectsAnUnknownAuthor(): void
    {
        $this->runner()->up($this->migrations);

        $this->expectException(PDOException::class);

        $this->requirePdo()->exec("INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, created_at, updated_at) "
            . "VALUES (1, 'question', NULL, 1, 0, 999, 'published', 'public', 'en', 'x', NOW(6), NOW(6))");
    }

    public function testDownReversesTheWholeSchema(): void
    {
        $runner = $this->runner();
        $runner->up($this->migrations);

        $report = $runner->down($this->migrations);

        self::assertSame([], $report->irreversibleSkipped, 'every core migration is reversible');
        self::assertCount(count($this->migrations), $report->applied);
        self::assertSame([], array_values(array_filter(
            $this->tables(),
            static fn (string $table): bool => !in_array($table, ['schema_migrations', 'schema_migration_lock'], true)
        )), 'only the migration journal remains; engine: ' . $this->engine());
    }
}
