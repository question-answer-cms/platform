<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;
use QuestionAnswer\Modules\Questions\DatabaseQuestionStore;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\TranslationService;
use QuestionAnswer\Modules\Questions\TranslationWorkflowService;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

/**
 * Translation workflow and four-eyes review against a real server (I18N-005).
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class TranslationWorkflowTest extends TestCase
{
    private PdoConnection $connection;

    private PdoTransactionManager $transactions;

    private TranslationService $translations;

    private TranslationWorkflowService $workflow;

    private int $nextId = 12000;

    private string $sourceId;

    private string $frenchId;

    private string $germanId;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run workflow tests against a server.');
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
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) VALUES "
            . "(42, 'translator@example.com', 'Translator', 'active', 'en', NOW(6), NOW(6)), "
            . "(43, 'reviewer@example.com', 'Reviewer', 'active', 'en', NOW(6), NOW(6)), "
            . "(44, 'editor@example.com', 'Editor', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->translations = new TranslationService($this->connection, $this->transactions);

        $nodeStore = new DatabaseContentNodeStore($this->connection);
        $questionStore = new DatabaseQuestionStore($this->connection);

        $this->workflow = new TranslationWorkflowService(
            $this->connection,
            $nodeStore,
            $questionStore,
            new RecordingAuthorizer([
                'translation.submit',
                'translation.review',
                'translation.publish',
                'translation.machine_draft',
            ]),
            $this->transactions,
        );

        $this->sourceId = $this->node('en', 42, 'English source');
        $this->frenchId = $this->node('fr', 42, 'French translation');
        $this->germanId = $this->node('de', 43, 'German translation');

        $group = $this->translations->createGroup($this->sourceId);
        $this->translations->addTranslation($group, $this->frenchId);
        $this->translations->addTranslation($group, $this->germanId);
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function node(string $locale, int $authorId, string $body): string
    {
        $id = (string) $this->nextId++;

        $this->connection->execute(
            'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
            . "VALUES (?, 'question', NULL, ?, 0, ?, 'draft', 'public', ?, ?, 'Title', ?, NOW(6), NOW(6))",
            [$id, $id, $authorId, $locale, $body, 'q-' . $id]
        );

        $this->connection->execute(
            "INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES (?, ?, ?, ?, NOW(6))",
            [(string) (900000 + (int) $id), $id, json_encode([['type' => 'paragraph', 'data' => ['text' => $body]]]), $authorId]
        );

        return $id;
    }

    /**
     * @return list<ContentBlock>
     */
    private function input(string $text): array
    {
        return [new ContentBlock('paragraph', ['text' => $text])];
    }

    /**
     * @return list<string>
     */
    private function auditActions(string $nodeId): array
    {
        $rows = $this->connection->fetchAll(
            "SELECT action, actor_id, details FROM audit_events WHERE target_type = 'translation' AND target_id = ? ORDER BY occurred_at ASC, id ASC",
            [$nodeId]
        );

        return array_map(static fn (array $row): string => (string) $row['action'], $rows);
    }

    public function testTheHappyPathGoesDraftToPublishedAndAuditsEveryStep(): void
    {
        self::assertSame('draft', $this->workflow->state($this->frenchId));

        $this->workflow->submit($this->actor('42'), $this->frenchId);
        self::assertSame('in_review', $this->workflow->state($this->frenchId));

        $this->workflow->approve($this->actor('43'), $this->frenchId);
        self::assertSame('approved', $this->workflow->state($this->frenchId));

        $this->workflow->publish($this->actor('43'), $this->frenchId);
        self::assertSame('published', $this->workflow->state($this->frenchId));

        $node = $this->connection->fetchOne('SELECT status, published_at FROM content_nodes WHERE id = ?', [$this->frenchId]);
        self::assertNotNull($node);
        self::assertSame('published', $node['status']);
        self::assertNotNull($node['published_at']);

        self::assertSame([
            'translation.workflow.submit',
            'translation.workflow.approve',
            'translation.workflow.publish',
        ], $this->auditActions($this->frenchId));
    }

    public function testAReviewerCannotApproveTheirOwnTranslation(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);

        // 42 authored the translation; even with the review ability they cannot approve it.
        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('own translation');

        $this->workflow->approve($this->actor('42'), $this->frenchId);
    }

    public function testAReviewerWhoEditedTheLatestRevisionCannotApprove(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);
        (new DatabaseQuestionStore($this->connection))
            ->addRevision($this->frenchId, $this->input('Edited by 44'), '44');

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('own translation');

        $this->workflow->approve($this->actor('44'), $this->frenchId);
    }

    public function testIllegalTransitionsAreRefused(): void
    {
        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('approve is only possible from in_review');

        $this->workflow->approve($this->actor('43'), $this->frenchId);
    }

    public function testPublishingBeforeApprovalIsRefused(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('publish is only possible from approved');

        $this->workflow->publish($this->actor('43'), $this->frenchId);
    }

    public function testSubmittingTwiceIsRefused(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('submit is only possible from draft');

        $this->workflow->submit($this->actor('42'), $this->frenchId);
    }

    public function testRejectingReturnsToDraftWithAReasonAndIsAudited(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);
        $this->workflow->reject($this->actor('43'), $this->frenchId, 'terminology');

        self::assertSame('draft', $this->workflow->state($this->frenchId));

        $row = $this->connection->fetchOne(
            "SELECT details FROM audit_events WHERE target_type = 'translation' AND target_id = ? AND action = 'translation.workflow.reject'",
            [$this->frenchId]
        );
        self::assertNotNull($row);
        $details = json_decode((string) $row['details'], true);
        self::assertIsArray($details);
        self::assertSame('terminology', $details['reason'] ?? null);
        self::assertSame('in_review', $details['from'] ?? null);
        self::assertSame('draft', $details['to'] ?? null);
    }

    public function testRejectingWithoutAReasonIsRefused(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('needs a reason');

        $this->workflow->reject($this->actor('43'), $this->frenchId, '  ');
    }

    public function testReopeningAPublishedTranslationNeedsAReasonAndIsAudited(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);
        $this->workflow->approve($this->actor('43'), $this->frenchId);
        $this->workflow->publish($this->actor('43'), $this->frenchId);

        $this->workflow->reopen($this->actor('43'), $this->frenchId, 'source changed');

        self::assertSame('draft', $this->workflow->state($this->frenchId));
        self::assertContains('translation.workflow.reopen', $this->auditActions($this->frenchId));
    }

    public function testTheSourceIsNotATranslationInTheWorkflow(): void
    {
        self::assertSame('none', $this->workflow->state($this->sourceId));

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('not a translation');

        $this->workflow->submit($this->actor('42'), $this->sourceId);
    }

    public function testAMachineDraftRecordsItsProviderAndIsDisclosed(): void
    {
        $revisionId = $this->workflow->recordMachineDraft($this->actor('42'), $this->germanId, 'DeepL', $this->input('Maschineller Entwurf'));

        $disclosure = $this->workflow->disclosure($this->germanId);

        self::assertNotNull($disclosure);
        self::assertSame('DeepL', $disclosure['provider']);
        self::assertNotSame('', $disclosure['generatedAt']);
        self::assertStringContainsString('DeepL', $disclosure['label']);

        $row = $this->connection->fetchOne(
            "SELECT details FROM audit_events WHERE target_type = 'translation' AND target_id = ? AND action = 'translation.workflow.machine_draft'",
            [$this->germanId]
        );
        self::assertNotNull($row);
        $details = json_decode((string) $row['details'], true);
        self::assertIsArray($details);
        self::assertSame('DeepL', $details['provider'] ?? null);
        self::assertIsString($details['generated_at'] ?? null);
        self::assertSame($revisionId, $details['revision_id'] ?? null);

        self::assertSame('draft', $this->workflow->state($this->germanId), 'a machine draft does not skip review');
    }

    public function testAHumanEditReplacesTheMachineDisclosure(): void
    {
        $this->workflow->recordMachineDraft($this->actor('42'), $this->germanId, 'DeepL', $this->input('Maschineller Entwurf'));
        self::assertNotNull($this->workflow->disclosure($this->germanId));

        (new DatabaseQuestionStore($this->connection))
            ->addRevision($this->germanId, $this->input('Human rewrite'), '43');

        self::assertNull($this->workflow->disclosure($this->germanId), 'the machine revision is no longer the latest');
    }

    public function testAMachineDraftMustNameItsProvider(): void
    {
        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('name its provider');

        $this->workflow->recordMachineDraft($this->actor('42'), $this->germanId, '   ', $this->input('text'));
    }

    public function testReviewingRequiresTheAbility(): void
    {
        $this->workflow->submit($this->actor('42'), $this->frenchId);

        $service = new TranslationWorkflowService(
            $this->connection,
            new DatabaseContentNodeStore($this->connection),
            new DatabaseQuestionStore($this->connection),
            new RecordingAuthorizer(['translation.submit']),
            $this->transactions,
        );

        $this->expectException(AuthorizationDenied::class);

        $service->approve($this->actor('43'), $this->frenchId);
    }
}
