<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\ContentFilter;
use QuestionAnswer\Modules\Admin\ContentModerationService;
use QuestionAnswer\Modules\Admin\ContentModerationStore;
use QuestionAnswer\Modules\Admin\ModerationContentItem;
use RuntimeException;

/**
 * Verifies ADMIN-002: administrators and moderators list, filter, edit, hide, restore,
 * and bulk-moderate content with audited reasons; destructive bulk actions require both
 * confirmation and step-up re-authentication; unauthorized actors are denied fail-closed.
 */
final class ContentModerationTest extends TestCase
{
    private const NOW = 1797460000;

    private string $compiledDir = '';

    /**
     * @var array<string, ModerationContentItem>
     */
    private array $items = [];

    /**
     * @var list<array{action: string, actor: ?string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>
     */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->items = [
            'q-1' => new ModerationContentItem(
                id: 'q-1',
                type: 'question',
                title: 'How to configure MySQL FULLTEXT?',
                body: 'Details about FULLTEXT indexing.',
                authorId: 'u-10',
                visibility: Visibility::PUBLIC,
                locale: 'en',
                updatedAt: self::NOW - 300,
            ),
            'q-2' => new ModerationContentItem(
                id: 'q-2',
                type: 'question',
                title: 'Spam link post',
                body: 'Buy cheap widgets.',
                authorId: 'u-11',
                visibility: Visibility::MODERATED,
                locale: 'de',
                updatedAt: self::NOW - 200,
            ),
            'a-1' => new ModerationContentItem(
                id: 'a-1',
                type: 'answer',
                title: 'Re: FULLTEXT',
                body: 'Use ngram parser for CJK.',
                authorId: 'u-10',
                visibility: Visibility::PUBLIC,
                locale: 'en',
                updatedAt: self::NOW - 100,
            ),
        ];
        $this->auditEntries = [];

        $this->compiledDir = sys_get_temp_dir() . '/qa-admin-002-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/admin', 0700, true);
    }

    protected function tearDown(): void
    {
        $compiled = $this->compiledDir . '/admin/moderation.php';

        if (is_file($compiled)) {
            unlink($compiled);
        }

        if (is_dir($this->compiledDir . '/admin')) {
            rmdir($this->compiledDir . '/admin');
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function item(string $id): ModerationContentItem
    {
        self::assertArrayHasKey($id, $this->items);

        return $this->items[$id];
    }

    private function createService(): ContentModerationService
    {
        $find = fn (string $id): ?ModerationContentItem => $this->items[$id] ?? null;

        $list = function (ContentFilter $filter): array {
            $result = [];

            foreach ($this->items as $item) {
                if ($filter->type !== null && $item->type !== $filter->type) {
                    continue;
                }

                if ($filter->visibility !== null && $item->visibility !== $filter->visibility) {
                    continue;
                }

                if ($filter->authorId !== null && $item->authorId !== $filter->authorId) {
                    continue;
                }

                if ($filter->locale !== null && $item->locale !== $filter->locale) {
                    continue;
                }

                if ($filter->query !== null && $filter->query !== '') {
                    $needle = strtolower($filter->query);
                    $haystack = strtolower($item->title . ' ' . $item->body);

                    if (!str_contains($haystack, $needle)) {
                        continue;
                    }
                }

                $result[] = $item;

                if (count($result) >= $filter->limit) {
                    break;
                }
            }

            return $result;
        };

        $updateContent = function (string $id, string $title, string $body, int $updatedAt): ModerationContentItem {
            $existing = $this->items[$id];
            $updated = new ModerationContentItem(
                id: $existing->id,
                type: $existing->type,
                title: $title,
                body: $body,
                authorId: $existing->authorId,
                visibility: $existing->visibility,
                locale: $existing->locale,
                updatedAt: $updatedAt,
            );
            $this->items[$id] = $updated;

            return $updated;
        };

        $setVisibility = function (string $id, Visibility $visibility, int $updatedAt): ModerationContentItem {
            $existing = $this->items[$id];
            $updated = new ModerationContentItem(
                id: $existing->id,
                type: $existing->type,
                title: $existing->title,
                body: $existing->body,
                authorId: $existing->authorId,
                visibility: $visibility,
                locale: $existing->locale,
                updatedAt: $updatedAt,
            );
            $this->items[$id] = $updated;

            return $updated;
        };

        $store = new class ($find, $list, $updateContent, $setVisibility) implements ContentModerationStore {
            /**
             * @param callable(string): ?ModerationContentItem $find
             * @param callable(ContentFilter): list<ModerationContentItem> $list
             * @param callable(string, string, string, int): ModerationContentItem $updateContent
             * @param callable(string, Visibility, int): ModerationContentItem $setVisibility
             */
            public function __construct(
                private readonly mixed $find,
                private readonly mixed $list,
                private readonly mixed $updateContent,
                private readonly mixed $setVisibility,
            ) {
            }

            public function findById(string $id): ?ModerationContentItem
            {
                return ($this->find)($id);
            }

            public function list(ContentFilter $filter): array
            {
                return ($this->list)($filter);
            }

            public function updateContent(
                string $id,
                string $title,
                string $body,
                int $updatedAt,
            ): ModerationContentItem {
                return ($this->updateContent)($id, $title, $body, $updatedAt);
            }

            public function setVisibility(
                string $id,
                Visibility $visibility,
                int $updatedAt,
            ): ModerationContentItem {
                return ($this->setVisibility)($id, $visibility, $updatedAt);
            }

            public function transactional(callable $callback): mixed
            {
                return $callback();
            }
        };

        $recordAudit = function (
            string $action,
            ?string $actor,
            string $targetId,
            string $outcome,
            array $metadata,
        ): void {
            /** @var array<string, scalar|null> $metadata */
            $this->auditEntries[] = [
                'action' => $action,
                'actor' => $actor,
                'targetId' => $targetId,
                'outcome' => $outcome,
                'metadata' => $metadata,
            ];
        };

        $audit = new class ($recordAudit) implements AuditLogger {
            /**
             * @param callable(string, ?string, string, string, array<string, scalar|null>): void $recorder
             */
            public function __construct(private readonly mixed $recorder)
            {
            }

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                ($this->recorder)($action, $actorUserId, $targetId, $outcome, $metadata);
            }
        };

        return new ContentModerationService($store, $audit, static fn (): int => self::NOW);
    }

    private function moderator(bool $withSudo = false): Actor
    {
        return new Actor(
            userId: 'u-mod',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['moderator'],
            sudoUntil: $withSudo ? self::NOW + 600 : null,
        );
    }

    private function admin(bool $withSudo = true): Actor
    {
        return new Actor(
            userId: 'u-admin',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $withSudo ? self::NOW + 600 : null,
        );
    }

    public function testModeratorCanListAndFilterContent(): void
    {
        $service = $this->createService();
        $mod = $this->moderator();

        self::assertCount(3, $service->listContent($mod));

        $filtered = $service->listContent($mod, new ContentFilter(
            type: 'question',
            visibility: Visibility::MODERATED,
            locale: 'de',
            query: 'spam',
        ));

        self::assertCount(1, $filtered);
        self::assertSame('q-2', $filtered[0]->id);
    }

    public function testModeratorCanEditHideAndRestoreWithAuditedReasons(): void
    {
        $service = $this->createService();
        $mod = $this->moderator();

        $edited = $service->editContent($mod, 'q-1', 'Updated FULLTEXT title', 'Clarified body.', 'Fix formatting');
        self::assertSame('Updated FULLTEXT title', $edited->title);
        self::assertSame(self::NOW, $edited->updatedAt);

        $hidden = $service->hideContent($mod, 'q-1', 'Off-topic spam');
        self::assertSame(Visibility::MODERATED, $hidden->visibility);

        $restored = $service->restoreContent($mod, 'q-1', 'Appeal approved');
        self::assertSame(Visibility::PUBLIC, $restored->visibility);

        self::assertCount(3, $this->auditEntries);
        self::assertSame('admin.content.edit', $this->auditEntries[0]['action']);
        self::assertSame('Fix formatting', $this->auditEntries[0]['metadata']['reason']);
        self::assertSame('admin.content.hide', $this->auditEntries[1]['action']);
        self::assertSame('Off-topic spam', $this->auditEntries[1]['metadata']['reason']);
        self::assertSame('admin.content.restore', $this->auditEntries[2]['action']);
        self::assertSame('Appeal approved', $this->auditEntries[2]['metadata']['reason']);
    }

    public function testDestructiveBulkActionRequiresConfirmationAndStepUp(): void
    {
        $service = $this->createService();
        $adminWithSudo = $this->admin(withSudo: true);
        $adminWithoutSudo = $this->admin(withSudo: false);
        $adminExpiredSudo = new Actor('u-admin', Actor::STATE_AUTHENTICATED, ['admin'], sudoUntil: self::NOW - 1);

        // Missing confirmation is refused and audited without mutating items.
        try {
            $service->bulkModerate($adminWithSudo, ['q-1', 'a-1'], 'delete', 'Spam wave', confirmed: false);
            self::fail('Unconfirmed destructive bulk action must be refused.');
        } catch (RuntimeException) {
            self::assertSame(Visibility::PUBLIC, $this->item('q-1')->visibility);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
            self::assertSame('confirmation_required', $this->auditEntries[0]['metadata']['reason']);
        }

        // Missing step-up sudo is refused and audited.
        try {
            $service->bulkModerate($adminWithoutSudo, ['q-1'], 'hide', 'Policy violation', confirmed: true);
            self::fail('Destructive bulk action without step-up must be refused.');
        } catch (RuntimeException) {
            self::assertSame(Visibility::PUBLIC, $this->item('q-1')->visibility);
            self::assertSame('step_up_required', $this->auditEntries[1]['metadata']['reason']);
        }

        // Expired step-up sudo is refused and audited.
        try {
            $service->bulkModerate($adminExpiredSudo, ['q-1'], 'delete', 'Policy violation', confirmed: true);
            self::fail('Destructive bulk action with expired step-up must be refused.');
        } catch (RuntimeException) {
            self::assertSame(Visibility::PUBLIC, $this->item('q-1')->visibility);
            self::assertSame('step_up_required', $this->auditEntries[2]['metadata']['reason']);
        }

        // Confirmed + valid step-up succeeds and audits each affected item plus summary.
        $result = $service->bulkModerate(
            $adminWithSudo,
            ['q-1', 'a-1', 'missing-id'],
            'delete',
            'Confirmed spam purge',
            confirmed: true,
        );

        self::assertSame('delete', $result->action);
        self::assertSame(['q-1', 'a-1'], $result->affectedIds);
        self::assertSame(['missing-id'], $result->skippedIds);
        self::assertSame(Visibility::DELETED, $this->item('q-1')->visibility);
        self::assertSame(Visibility::DELETED, $this->item('a-1')->visibility);
        // 3 denied + 2 per-item + 1 summary = 6 audit entries
        self::assertCount(6, $this->auditEntries);
        self::assertSame('admin.content.bulk.delete', $this->auditEntries[5]['action']);
        self::assertSame('success', $this->auditEntries[5]['outcome']);
    }

    public function testNonDestructiveBulkRestoreSucceedsWithoutStepUpAndAudits(): void
    {
        $service = $this->createService();
        $mod = $this->moderator(withSudo: false);

        $result = $service->bulkModerate($mod, ['q-2'], 'restore', 'False positive filter');

        self::assertSame(['q-2'], $result->affectedIds);
        self::assertSame(Visibility::PUBLIC, $this->item('q-2')->visibility);
        self::assertCount(2, $this->auditEntries);
        self::assertSame('admin.content.bulk.restore', $this->auditEntries[1]['action']);
    }

    /**
     * @return iterable<string, array{Actor}>
     */
    public static function unauthorizedActorProvider(): iterable
    {
        yield 'anonymous visitor' => [Actor::anonymous()];
        yield 'member role' => [
            new Actor('u-mem', Actor::STATE_AUTHENTICATED, ['member'], sudoUntil: self::NOW + 600),
        ];
        yield 'pending MFA admin' => [
            new Actor('u-admin', Actor::STATE_PENDING_MFA, ['admin'], sudoUntil: self::NOW + 600),
        ];
        yield 'pending MFA moderator' => [
            new Actor('u-mod', Actor::STATE_PENDING_MFA, ['moderator'], sudoUntil: self::NOW + 600),
        ];
        yield 'bearer token admin' => [
            new Actor(
                'u-admin',
                Actor::STATE_AUTHENTICATED,
                ['admin'],
                tokenScopes: ['admin:write'],
                sudoUntil: self::NOW + 600,
            ),
        ];
        yield 'bearer token moderator' => [
            new Actor(
                'u-mod',
                Actor::STATE_AUTHENTICATED,
                ['moderator'],
                tokenScopes: ['mod:write'],
                sudoUntil: self::NOW + 600,
            ),
        ];
    }

    #[DataProvider('unauthorizedActorProvider')]
    public function testUnauthorizedActorsAreDeniedAndAudited(Actor $actor): void
    {
        $service = $this->createService();

        try {
            $service->hideContent($actor, 'q-1', 'Unauthorized attempt');
            self::fail('Unauthorized actor must be denied moderation.');
        } catch (RuntimeException) {
            self::assertSame(Visibility::PUBLIC, $this->item('q-1')->visibility);
            self::assertCount(1, $this->auditEntries);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
            self::assertSame('forbidden', $this->auditEntries[0]['metadata']['reason']);
        }
    }

    public function testRejectsEmptyReasonAndUnknownBulkAction(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        try {
            $service->hideContent($admin, 'q-1', '   ');
            self::fail('Empty moderation reason must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(Visibility::PUBLIC, $this->item('q-1')->visibility);
        }

        $this->expectException(InvalidArgumentException::class);
        $service->bulkModerate($admin, ['q-1'], 'purge_all', 'Invalid action', confirmed: true);
    }

    public function testModerationTemplateCompilesAndEscapesUntrustedTitles(): void
    {
        $templatePath = dirname(__DIR__, 3) . '/resources/views/admin/moderation.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/admin/moderation.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('admin/moderation', [
            'items' => [
                new ModerationContentItem(
                    id: 'q-xss',
                    type: 'question',
                    title: 'Bad <script>alert(1)</script> title',
                    body: 'Body',
                    authorId: 'u-99',
                    visibility: Visibility::MODERATED,
                    locale: 'en',
                    updatedAt: self::NOW,
                ),
            ],
            'filterAction' => '/admin/moderation',
            'bulkAction' => '/admin/moderation/bulk',
            'csrfToken' => 'csrf-moderation-example',
            'query' => '" onclick="alert(1)',
        ]);

        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('csrf-moderation-example', $html);
    }
}
