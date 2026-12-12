<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Questions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Modules\Questions\ContentNode;
use QuestionAnswer\Modules\Questions\ContentNodeRejected;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\ContentNodeType;
use QuestionAnswer\Tests\Support\Content\InMemoryContentNodeStore;

#[CoversClass(ContentNodeService::class)]
#[CoversClass(ContentNode::class)]
final class ContentNodeServiceTest extends TestCase
{
    private InMemoryContentNodeStore $store;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    private ?ResourceChange $lastChange = null;

    private int $transactions = 0;

    private bool $inTransaction = false;

    /**
     * @var list<bool>
     */
    private array $publishedInsideTransaction = [];

    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->store = new InMemoryContentNodeStore();
    }

    private function service(): ContentNodeService
    {
        $transactions = new class ($this) implements TransactionManager {
            public function __construct(private readonly ContentNodeServiceTest $test)
            {
            }

            public function run(callable $callback): mixed
            {
                return $this->test->runInTransaction($callback);
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };

        $bus = new class ($this) implements InvalidationBus {
            public function __construct(private readonly ContentNodeServiceTest $test)
            {
            }

            public function publish(ResourceChange $change): void
            {
                $this->test->recordChange($change);
            }
        };

        return new ContentNodeService(
            $this->store,
            $transactions,
            $bus,
            new ContentNodeRules(),
            fn (): string => (string) $this->nextId++,
        );
    }

    /**
     * @param callable(): mixed $callback
     */
    public function runInTransaction(callable $callback): mixed
    {
        $this->transactions++;
        $wasInside = $this->inTransaction;
        $this->inTransaction = true;

        try {
            return $callback();
        } finally {
            $this->inTransaction = $wasInside;
        }
    }


    private function lastChange(): ResourceChange
    {
        self::assertNotNull($this->lastChange, 'a change should have been published');

        return $this->lastChange;
    }
    public function recordChange(ResourceChange $change): void
    {
        $this->changes[] = $change;
        $this->lastChange = $change;
        $this->publishedInsideTransaction[] = $this->inTransaction;
    }

    public function testAQuestionIsCreatedAsItsOwnRoot(): void
    {
        $node = $this->service()->create(ContentNodeType::Question, null, '42', 'en');

        self::assertSame('question', $node->type->value);
        self::assertNull($node->parentId);
        self::assertSame($node->id, $node->rootId);
        self::assertSame(0, $node->depth);
        self::assertSame(1, $this->store->inserts);
    }

    public function testAnAnswerSharesItsQuestionsRoot(): void
    {
        $service = $this->service();
        $question = $service->create(ContentNodeType::Question, null, '42', 'en');

        $answer = $service->create(ContentNodeType::Answer, $question->id, '7', 'en');

        self::assertSame($question->rootId, $answer->rootId);
        self::assertSame(1, $answer->depth);
        self::assertSame($question->id, $answer->parentId);
    }

    public function testACreationPublishesAChange(): void
    {
        $this->service()->create(ContentNodeType::Question, null, '42', 'de-DE');

        self::assertCount(1, $this->changes);
        self::assertSame('question', $this->lastChange()->resourceType);
        self::assertSame(['de-DE'], $this->lastChange()->locales);
        self::assertSame(['created'], $this->lastChange()->changedFields);
        self::assertFalse($this->lastChange()->becameNonPublic);
    }

    public function testACreationRunsInATransaction(): void
    {
        $this->service()->create(ContentNodeType::Question, null, '42', 'en');

        self::assertSame(1, $this->transactions);
    }

    public function testTheChangeIsPublishedInsideTheTransaction(): void
    {
        $this->service()->create(ContentNodeType::Question, null, '42', 'en');

        self::assertSame([true], $this->publishedInsideTransaction, 'a rolled-back write must never be announced');
    }

    public function testAnAnswerBeneathAMissingParentIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->service()->create(ContentNodeType::Answer, 'does-not-exist', '42', 'en');
    }

    public function testAnAnswerBeneathAnAnswerIsRefused(): void
    {
        $service = $this->service();
        $question = $service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $service->create(ContentNodeType::Answer, $question->id, '42', 'en');

        $this->expectException(ContentNodeRejected::class);

        $service->create(ContentNodeType::Answer, $answer->id, '42', 'en');
    }

    public function testAnUnknownInitialStatusIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->service()->create(ContentNodeType::Question, null, '42', 'en', status: 'suspended');
    }

    public function testHidingAPublishedNodeMarksTheChangeAsNonPublic(): void
    {
        $service = $this->service();
        $question = $service->create(ContentNodeType::Question, null, '42', 'en');
        $this->changes = [];
        $this->lastChange = null;

        $moderated = $service->transitionStatus($question->id, 'moderated');

        self::assertSame('moderated', $moderated->status);
        self::assertSame(['status'], $this->lastChange()->changedFields);
        self::assertTrue($this->lastChange()->becameNonPublic);
    }

    public function testAPrivateVisibilityChangeMarksTheChangeAsNonPublic(): void
    {
        $service = $this->service();
        $question = $service->create(ContentNodeType::Question, null, '42', 'en');
        $this->changes = [];
        $this->lastChange = null;

        $private = $service->transitionVisibility($question->id, 'private');

        self::assertSame('private', $private->visibility);
        self::assertSame(['visibility'], $this->lastChange()->changedFields);
        self::assertTrue($this->lastChange()->becameNonPublic);
    }

    public function testAnIllegalStatusTransitionIsRefused(): void
    {
        $service = $this->service();
        $question = $service->create(ContentNodeType::Question, null, '42', 'en');

        $this->expectException(ContentNodeRejected::class);

        $service->transitionStatus($question->id, 'draft');
    }

    public function testALeafCanBeMovedToAnotherQuestion(): void
    {
        $service = $this->service();
        $first = $service->create(ContentNodeType::Question, null, '42', 'en');
        $second = $service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $service->create(ContentNodeType::Answer, $first->id, '42', 'en');
        $this->changes = [];
        $this->lastChange = null;

        $moved = $service->move($answer->id, $second->id);

        self::assertSame($second->id, $moved->parentId);
        self::assertSame($second->rootId, $moved->rootId);
        self::assertSame(1, $moved->depth);
        self::assertSame(['parent_id'], $this->lastChange()->changedFields);
    }

    public function testANodeWithChildrenCannotBeMoved(): void
    {
        $service = $this->service();
        $first = $service->create(ContentNodeType::Question, null, '42', 'en');
        $second = $service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $service->create(ContentNodeType::Answer, $first->id, '42', 'en');
        $service->create(ContentNodeType::Comment, $answer->id, '42', 'en');

        $this->expectException(ContentNodeRejected::class);

        $service->move($answer->id, $second->id);
    }

    public function testANodeCannotBeMovedBeneathItsOwnDescendant(): void
    {
        $service = $this->service();
        $question = $service->create(ContentNodeType::Question, null, '42', 'en');
        $answer = $service->create(ContentNodeType::Answer, $question->id, '42', 'en');

        // Moving the answer beneath itself: the candidate parent is the node, so the ancestor list
        // contains the node's own id and the cycle check refuses it.
        $this->expectException(ContentNodeRejected::class);

        $service->move($answer->id, $answer->id);
    }

    public function testMovingAnUnknownNodeIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->service()->move('missing', null);
    }

    public function testTransitioningAnUnknownNodeIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->service()->transitionStatus('missing', 'hidden');
    }
}
