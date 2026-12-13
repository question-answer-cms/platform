<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Questions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Questions\ContentNode;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\ContentNodeType;
use QuestionAnswer\Modules\Questions\ModerationService;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\RevisionHistory;
use QuestionAnswer\Tests\Support\Content\InMemoryContentNodeStore;
use QuestionAnswer\Tests\Support\Content\InMemoryModerationStore;
use QuestionAnswer\Tests\Support\Content\InMemoryQuestionStore;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

#[CoversClass(ModerationService::class)]
#[CoversClass(RevisionHistory::class)]
final class ModerationServiceTest extends TestCase
{
    private InMemoryContentNodeStore $nodeStore;

    private InMemoryModerationStore $moderation;

    private InMemoryQuestionStore $revisions;

    private ?ResourceChange $lastChange = null;

    private int $nextId = 100;

    protected function setUp(): void
    {
        $this->nodeStore = new InMemoryContentNodeStore();
        $this->moderation = new InMemoryModerationStore();
        $this->revisions = new InMemoryQuestionStore();
    }

    private function transactions(): TransactionManager
    {
        return new class implements TransactionManager {
            public function run(callable $callback): mixed
            {
                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };
    }

    private function bus(): InvalidationBus
    {
        return new class ($this) implements InvalidationBus {
            public function __construct(private readonly ModerationServiceTest $test)
            {
            }

            public function publish(ResourceChange $change): void
            {
                $this->test->record($change);
            }
        };
    }

    public function record(ResourceChange $change): void
    {
        $this->lastChange = $change;
    }

    private function lastChange(): ResourceChange
    {
        self::assertNotNull($this->lastChange, 'a change should have been published');

        return $this->lastChange;
    }

    /**
     * @param list<string> $allowed
     */
    private function service(array $allowed = ['moderation.hide', 'moderation.restore', 'moderation.lock', 'content.verify', 'revision.restore']): ModerationService
    {
        $authorizer = new RecordingAuthorizer($allowed);
        $tx = $this->transactions();
        $bus = $this->bus();

        $nodes = new ContentNodeService(
            $this->nodeStore,
            $tx,
            $bus,
            new ContentNodeRules(),
            fn (): string => (string) $this->nextId++,
        );

        return new ModerationService($nodes, $this->nodeStore, $this->moderation, $authorizer, $tx, $bus);
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['moderator']);
    }

    private function node(string $status = 'published'): ContentNode
    {
        $node = new ContentNode(
            id: '1',
            type: ContentNodeType::Question,
            parentId: null,
            rootId: '1',
            depth: 0,
            authorId: '42',
            status: $status,
            visibility: 'public',
            locale: 'en',
        );

        $this->nodeStore->insert($node);

        return $node;
    }

    public function testHidingRecordsTheReasonAndInvalidatesPublicly(): void
    {
        $node = $this->node();

        $hidden = $this->service()->hide($this->actor(), $node->id, 'Off-topic and spam.');

        self::assertSame('moderated', $hidden->status);
        self::assertSame('Off-topic and spam.', $this->moderation->metadata($node->id)['reason'] ?? null);
        self::assertTrue($this->lastChange()->becameNonPublic, 'a hide must invalidate the public projection');
    }

    public function testHidingRequiresAReason(): void
    {
        $node = $this->node();

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('needs a reason');

        $this->service()->hide($this->actor(), $node->id, '   ');
    }

    public function testOnlyPublishedContentCanBeHidden(): void
    {
        $node = $this->node('moderated');

        $this->expectException(QuestionRejected::class);

        $this->service()->hide($this->actor(), $node->id, 'Duplicate.');
    }

    public function testRestoringRequiresAHiddenNodeAndAReason(): void
    {
        $node = $this->node('moderated');

        $restored = $this->service()->restore($this->actor(), $node->id, 'Restored after review.');

        self::assertSame('published', $restored->status);
        self::assertFalse($this->lastChange()->becameNonPublic);
    }

    public function testRestoringPublishedContentIsRefused(): void
    {
        $node = $this->node();

        $this->expectException(QuestionRejected::class);

        $this->service()->restore($this->actor(), $node->id, 'Nothing to restore.');
    }

    public function testLockingAndUnlocking(): void
    {
        $service = $this->service();
        $node = $this->node();

        $service->lock($this->actor(), $node->id, 'Locked during a dispute.');

        self::assertTrue($service->isLocked($node->id));

        $service->unlock($this->actor(), $node->id);

        self::assertFalse($service->isLocked($node->id));
    }

    public function testModerationIsAuthorised(): void
    {
        $node = $this->node();

        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: ['moderation.restore'])->hide($this->actor(), $node->id, 'Spam.');
    }

    public function testTheEditorialGateRefusesUnverifiedContent(): void
    {
        $service = $this->service();
        $node = $this->node('draft');

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('not been editorially verified');

        $service->assertVerified($node->id);
    }

    public function testVerifyingOpensTheEditorialGate(): void
    {
        $service = $this->service();
        $node = $this->node('draft');

        $service->verify($this->actor(), $node->id);
        $service->assertVerified($node->id);

        self::assertSame('verified', $this->moderation->metadata($node->id)['verification'] ?? null);
    }

    public function testRestoringARevisionAddsANewOne(): void
    {
        $node = $this->node();
        $this->revisions->addRevision($node->id, [new ContentBlock('paragraph', ['text' => 'First version.'])], '42');

        $first = $this->revisions->latestRevision($node->id);
        self::assertNotNull($first);

        $this->revisions->addRevision($node->id, [new ContentBlock('paragraph', ['text' => 'Second version.'])], '42');

        $history = new RevisionHistory(
            $this->nodeStore,
            $this->revisions,
            new RecordingAuthorizer(['revision.restore']),
            $this->transactions(),
            $this->bus(),
        );

        $history->restore($this->actor(), $node->id, $first['id']);

        $latest = $history->latest($node->id);

        self::assertNotNull($latest);
        self::assertSame('First version.', $latest['blocks'][0]['data']['text']);
        self::assertSame(3, $this->revisions->revisionCount($node->id), 'history keeps the rollback as a revision');
    }

    public function testRestoringAnUnknownRevisionIsRefused(): void
    {
        $node = $this->node();

        $history = new RevisionHistory(
            $this->nodeStore,
            $this->revisions,
            new RecordingAuthorizer(['revision.restore']),
            $this->transactions(),
            $this->bus(),
        );

        $this->expectException(QuestionRejected::class);

        $history->restore($this->actor(), $node->id, 'missing');
    }
}
