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
use QuestionAnswer\Modules\Questions\AnswerInput;
use QuestionAnswer\Modules\Questions\AnswerService;
use QuestionAnswer\Modules\Questions\ContentNode;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\ContentNodeType;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Tests\Support\Content\InMemoryAnswerStore;
use QuestionAnswer\Tests\Support\Content\InMemoryContentNodeStore;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

#[CoversClass(AnswerService::class)]
#[CoversClass(AnswerInput::class)]
final class AnswerServiceTest extends TestCase
{
    private InMemoryContentNodeStore $nodeStore;

    private InMemoryAnswerStore $store;

    private RecordingAuthorizer $authorizer;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    private int $transactions = 0;

    private int $nextId = 100;

    protected function setUp(): void
    {
        $this->nodeStore = new InMemoryContentNodeStore();
        $this->store = new InMemoryAnswerStore();
        $this->authorizer = new RecordingAuthorizer([
            'question.create', 'question.edit', 'question.publish', 'question.close', 'question.delete',
            'answer.create', 'answer.edit', 'answer.delete',
        ]);
    }

    private function service(): AnswerService
    {
        $transactions = new class ($this) implements TransactionManager {
            public function __construct(private readonly AnswerServiceTest $test)
            {
            }

            public function run(callable $callback): mixed
            {
                $this->test->enterTransaction();

                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };

        $bus = new class ($this->changes) implements InvalidationBus {
            /**
             * @param list<ResourceChange> $changes
             */
            public function __construct(private array &$changes)
            {
            }

            public function publish(ResourceChange $change): void
            {
                $this->changes[] = $change;
            }
        };

        $nodes = new ContentNodeService(
            $this->nodeStore,
            $transactions,
            $bus,
            new ContentNodeRules(),
            fn (): string => (string) $this->nextId++,
        );

        return new AnswerService($nodes, $this->nodeStore, $this->store, $this->authorizer, $transactions, $bus);
    }

    public function enterTransaction(): void
    {
        $this->transactions++;
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function input(string $text = 'Try the reset link again.'): AnswerInput
    {
        return new AnswerInput([new ContentBlock('paragraph', ['text' => $text])]);
    }

    private function question(string $status = 'published'): ContentNode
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
    public function testAnAnswerIsAddedToAPublishedQuestion(): void
    {
        $service = $this->service();
        $question = $this->question();

        $answer = $service->create($this->actor(), $question->id, $this->input());

        self::assertSame(ContentNodeType::Answer, $answer->type);
        self::assertSame($question->id, $answer->parentId);
        self::assertSame(1, $this->store->answerCount($question->id));
        self::assertNotNull($service->latestRevision($answer->id));
    }

    public function testTheCounterMovesInsideTheTransaction(): void
    {
        $service = $this->service();
        $question = $this->question();

        $service->create($this->actor(), $question->id, $this->input());

        self::assertGreaterThanOrEqual(1, $this->transactions, 'the write happens inside a transaction');
        self::assertSame(1, $this->store->answerCount($question->id));
    }

    public function testTheThreadAndTheAnswerAreBothInvalidated(): void
    {
        $service = $this->service();
        $question = $this->question();
        $this->changes = [];

        $service->create($this->actor(), $question->id, $this->input());

        $types = array_map(static fn (ResourceChange $change): string => $change->resourceType, $this->changes);

        self::assertContains('answer', $types);
        self::assertContains('question', $types, 'the thread page contains the answer');
    }

    public function testAClosedQuestionRefusesNewAnswers(): void
    {
        $service = $this->service();
        $question = $this->question('moderated');

        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('not open for answers');

        $service->create($this->actor(), $question->id, $this->input());
    }

    public function testADraftQuestionRefusesNewAnswers(): void
    {
        $service = $this->service();
        $question = $this->question('draft');

        $this->expectException(QuestionRejected::class);

        $service->create($this->actor(), $question->id, $this->input());
    }

    public function testADeletedQuestionRefusesNewAnswers(): void
    {
        $service = $this->service();
        $question = $this->question('deleted');

        $this->expectException(QuestionRejected::class);

        $service->create($this->actor(), $question->id, $this->input());
    }

    public function testAnUnknownQuestionRefusesNewAnswers(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->create($this->actor(), 'missing', $this->input());
    }

    public function testCreatingAnAnswerIsAuthorised(): void
    {
        $this->authorizer = new RecordingAuthorizer(['answer.edit']);
        $service = $this->service();
        $question = $this->question();

        $this->expectException(AuthorizationDenied::class);

        $service->create($this->actor(), $question->id, $this->input());
    }

    public function testAnAnswerIsEditedWithANewRevision(): void
    {
        $service = $this->service();
        $question = $this->question();
        $answer = $service->create($this->actor(), $question->id, $this->input());

        $service->edit($this->actor(), $answer->id, $this->input('Edited body.'));

        $revision = $service->latestRevision($answer->id);

        self::assertNotNull($revision);
        self::assertSame('Edited body.', $revision['blocks'][0]['data']['text']);
    }

    public function testAClosedQuestionRefusesEdits(): void
    {
        $service = $this->service();
        $question = $this->question();
        $answer = $service->create($this->actor(), $question->id, $this->input());

        $this->nodeStore->update(new ContentNode(
            id: $question->id,
            type: $question->type,
            parentId: $question->parentId,
            rootId: $question->rootId,
            depth: $question->depth,
            authorId: $question->authorId,
            status: 'moderated',
            visibility: $question->visibility,
            locale: $question->locale,
        ));

        $this->expectException(QuestionRejected::class);

        $service->edit($this->actor(), $answer->id, $this->input('Too late.'));
    }

    public function testDeletingAnAnswerDecrementsTheCounter(): void
    {
        $service = $this->service();
        $question = $this->question();
        $answer = $service->create($this->actor(), $question->id, $this->input());

        self::assertSame(1, $this->store->answerCount($question->id));

        $deleted = $service->delete($this->actor(), $answer->id);

        self::assertSame('deleted', $deleted->status);
        self::assertSame(0, $this->store->answerCount($question->id));
    }

    public function testDeletingTwiceRefusesRatherThanDoubleDecrementing(): void
    {
        $service = $this->service();
        $question = $this->question();
        $answer = $service->create($this->actor(), $question->id, $this->input());

        $service->delete($this->actor(), $answer->id);

        $this->expectException(QuestionRejected::class);

        $service->delete($this->actor(), $answer->id);
    }

    public function testTheCounterStaysConsistentAcrossSeveralAnswers(): void
    {
        $service = $this->service();
        $question = $this->question();

        $first = $service->create($this->actor(), $question->id, $this->input());
        $second = $service->create($this->actor(), $question->id, $this->input());
        $service->create($this->actor(), $question->id, $this->input());

        self::assertSame(3, $this->store->answerCount($question->id));

        $service->delete($this->actor(), $first->id);
        $service->delete($this->actor(), $second->id);

        self::assertSame(1, $this->store->answerCount($question->id));
    }

    public function testEditingAnUnknownAnswerIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->edit($this->actor(), 'missing', $this->input());
    }
}
