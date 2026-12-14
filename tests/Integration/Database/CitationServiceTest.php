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
use QuestionAnswer\Modules\Questions\CitationInput;
use QuestionAnswer\Modules\Questions\CitationService;
use QuestionAnswer\Modules\Questions\DatabaseCitationStore;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Citations and the canonical answer against a real server.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class CitationServiceTest extends TestCase
{
    private PDO $pdo;

    private PdoConnection $connection;

    private CitationService $service;

    private int $nextId = 4000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run citation tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($this->pdo);

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');

        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (is_string($table)) {
                $this->pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        $transactions = new PdoTransactionManager($this->pdo);

        (new MigrationRunner($this->connection, $transactions, new MigrationLock($this->pdo)))
            ->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (7, 'editor@example.com', 'Editor', 'active', 'en', NOW(6), NOW(6))"
        );

        $bus = new class implements InvalidationBus {
            public function publish(ResourceChange $change): void
            {
            }
        };

        $this->service = new CitationService(
            new DatabaseCitationStore($this->connection),
            new RecordingAuthorizer(['citation.attach', 'citation.verify', 'answer.canonical']),
            $transactions,
            $bus,
        );
    }

    private function actor(): Actor
    {
        return new Actor(userId: '7', state: Actor::STATE_AUTHENTICATED, roles: ['editor']);
    }

    private function node(string $type = 'question', ?string $parentId = null): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, 7, ?, ?, ?, ?, ?, ?, NOW(6), NOW(6))',
            [$id, $type, $parentId, $parentId ?? $id, $parentId === null ? 0 : 1, 'published', 'public', 'en', 'Body', 'Title', 'q-' . $id],
        );

        return $id;
    }

    public function testACitationIsStoredAndListed(): void
    {
        $questionId = $this->node();

        $this->service->attach($this->actor(), $questionId, new CitationInput('https://example.com/docs', 'Docs', '2026-01-15'));

        $citations = $this->service->forNode($questionId);

        self::assertCount(1, $citations);
        self::assertSame('https://example.com/docs', $citations[0]->url);
        self::assertSame('2026-01-15', $citations[0]->accessedAt);
        self::assertFalse($citations[0]->verified);
    }

    public function testTheSameUrlCannotBeCitedTwiceOnANode(): void
    {
        $questionId = $this->node();
        $this->service->attach($this->actor(), $questionId, new CitationInput('https://example.com/docs', 'Docs', '2026-01-15'));

        $this->expectException(QuestionRejected::class);

        $this->service->attach($this->actor(), $questionId, new CitationInput('https://example.com/docs', 'Docs again', '2026-01-16'));
    }

    public function testVerifyingPersistsTheFlag(): void
    {
        $questionId = $this->node();
        $citation = $this->service->attach($this->actor(), $questionId, new CitationInput('https://example.com/docs', 'Docs', '2026-01-15'));

        $this->service->verify($this->actor(), $citation->id);

        self::assertTrue($this->service->forNode($questionId)[0]->verified);
    }

    public function testTheCanonicalAnswerIsPersistedAndReplaceable(): void
    {
        $questionId = $this->node();
        $first = $this->node('answer', $questionId);
        $second = $this->node('answer', $questionId);

        $this->service->markCanonical($this->actor(), $questionId, $first);
        self::assertSame($first, $this->service->canonicalAnswer($questionId));

        $this->service->markCanonical($this->actor(), $questionId, $second);
        self::assertSame($second, $this->service->canonicalAnswer($questionId));

        $this->service->clearCanonical($this->actor(), $questionId);
        self::assertNull($this->service->canonicalAnswer($questionId));
    }

    public function testDeletingTheCanonicalAnswerClearsTheMark(): void
    {
        $questionId = $this->node();
        $answerId = $this->node('answer', $questionId);

        $this->service->markCanonical($this->actor(), $questionId, $answerId);

        // The self-reference is ON DELETE SET NULL.
        $this->connection->execute('DELETE FROM content_nodes WHERE id = ?', [$answerId]);

        self::assertNull($this->service->canonicalAnswer($questionId));
    }

    public function testAnAnswerFromAnotherQuestionIsRefused(): void
    {
        $questionId = $this->node();
        $otherQuestion = $this->node();
        $answer = $this->node('answer', $otherQuestion);

        $this->expectException(QuestionRejected::class);

        $this->service->markCanonical($this->actor(), $questionId, $answer);
    }
}
