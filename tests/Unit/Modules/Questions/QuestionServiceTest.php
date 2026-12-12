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
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\ContentNodeType;
use QuestionAnswer\Modules\Questions\QuestionInput;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\QuestionService;
use QuestionAnswer\Modules\Questions\Slug;
use QuestionAnswer\Tests\Support\Content\InMemoryContentNodeStore;
use QuestionAnswer\Tests\Support\Content\InMemoryQuestionStore;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

#[CoversClass(QuestionService::class)]
#[CoversClass(QuestionInput::class)]
#[CoversClass(Slug::class)]
#[CoversClass(QuestionRejected::class)]
final class QuestionServiceTest extends TestCase
{
    private InMemoryContentNodeStore $nodeStore;

    private InMemoryQuestionStore $store;

    private RecordingAuthorizer $authorizer;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->nodeStore = new InMemoryContentNodeStore();
        $this->store = new InMemoryQuestionStore();
        $this->authorizer = new RecordingAuthorizer();
    }

    /**
     * @param list<string> $allowed
     */
    private function service(array $allowed = ['question.create', 'question.edit', 'question.publish', 'question.close', 'question.delete']): QuestionService
    {
        $this->authorizer = new RecordingAuthorizer($allowed);

        $transactions = new class implements TransactionManager {
            public function run(callable $callback): mixed
            {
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

        return new QuestionService(
            new ContentNodeService(
                $this->nodeStore,
                $transactions,
                $bus,
                new ContentNodeRules(),
                fn (): string => (string) $this->nextId++,
            ),
            $this->nodeStore,
            $this->store,
            $this->authorizer,
            $transactions,
            $bus,
        );
    }


    private function lastChange(): ResourceChange
    {
        self::assertNotSame([], $this->changes, 'a change should have been published');

        return $this->changes[count($this->changes) - 1];
    }
    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['author']);
    }

    private function input(string $title = 'How do I reset my password?', ?string $slug = null, string $locale = 'en'): QuestionInput
    {
        return new QuestionInput(
            title: $title,
            blocks: [new ContentBlock('paragraph', ['text' => 'I cannot log in.'])],
            locale: $locale,
            slug: $slug,
        );
    }

    public function testAQuestionIsCreatedWithADerivedSlug(): void
    {
        $node = $this->service()->create($this->actor(), $this->input());

        self::assertSame(ContentNodeType::Question, $node->type);
        self::assertSame('how-do-i-reset-my-password', $this->store->slugOf($node->id));
        self::assertSame(1, $this->store->revisionCount($node->id), 'creation stores the first revision');
    }

    public function testAnExplicitSlugIsUsed(): void
    {
        $node = $this->service()->create($this->actor(), $this->input(slug: 'password-reset'));

        self::assertSame('password-reset', $this->store->slugOf($node->id));
    }

    public function testASecondQuestionWithTheSameTitleGetsASuffix(): void
    {
        $service = $this->service();
        $first = $service->create($this->actor(), $this->input());
        $second = $service->create($this->actor(), $this->input());

        self::assertNotSame($this->store->slugOf($first->id), $this->store->slugOf($second->id));
        self::assertStringEndsWith('-2', (string) $this->store->slugOf($second->id));
    }

    public function testTheSameSlugIsAllowedInAnotherLocale(): void
    {
        $service = $this->service();
        $service->create($this->actor(), $this->input(slug: 'password-reset', locale: 'en'));
        $german = $service->create($this->actor(), $this->input(slug: 'password-reset', locale: 'de'));

        self::assertSame('password-reset', $this->store->slugOf($german->id));
    }

    public function testAuthorisationIsCheckedBeforeAnythingIsWritten(): void
    {
        $service = $this->service(allowed: []);

        try {
            $service->create($this->actor(), $this->input());
            self::fail('expected denial');
        } catch (AuthorizationDenied) {
            self::assertSame(['question.create', 'question'], $this->authorizer->checks[0]);
            self::assertSame(0, $this->nodeStore->inserts, 'nothing may be written before the check');
        }
    }

    public function testAnUnauthorisedActorCannotCreate(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: ['question.edit'])->create($this->actor(), $this->input());
    }

    public function testEditingStoresAnotherRevision(): void
    {
        $service = $this->service();
        $node = $service->create($this->actor(), $this->input());

        $service->edit($this->actor(), $node->id, $this->input('How do I reset my password safely?'));

        self::assertSame(2, $this->store->revisionCount($node->id));
    }

    public function testTheSlugIsFixedOncePublished(): void
    {
        $service = $this->service();
        $node = $service->create($this->actor(), $this->input());

        // A freshly created question is a draft, so a rename is allowed.
        $service->edit($this->actor(), $node->id, $this->input(slug: 'renamed-draft'));
        self::assertSame('renamed-draft', $this->store->slugOf($node->id));

        // Once published, the slug must not move.
        $service->publish($this->actor(), $node->id);

        $this->expectException(QuestionRejected::class);

        $service->edit($this->actor(), $node->id, $this->input(slug: 'another-slug'));
    }

    public function testEditingAnotherQuestionsSlugIsRefused(): void
    {
        $service = $this->service();
        $first = $service->create($this->actor(), $this->input());
        $second = $service->create($this->actor(), $this->input('A different question entirely'));

        $this->expectException(QuestionRejected::class);

        $service->edit($this->actor(), $second->id, $this->input(slug: (string) $this->store->slugOf($first->id)));
    }

    public function testAnEditPublishesAChange(): void
    {
        $service = $this->service();
        $node = $service->create($this->actor(), $this->input());
        $this->changes = [];

        $service->edit($this->actor(), $node->id, $this->input('How do I reset my password safely?'));

        self::assertCount(1, $this->changes);
        self::assertSame(['title', 'slug', 'body'], $this->lastChange()->changedFields);
        self::assertSame('question', $this->lastChange()->resourceType);
    }

    public function testClosingAQuestionNeedsTheCloseAbility(): void
    {
        $service = $this->service(allowed: ['question.create', 'question.publish', 'question.close']);
        $node = $service->create($this->actor(), $this->input());
        $service->publish($this->actor(), $node->id);

        $closed = $service->close($this->actor(), $node->id);

        self::assertSame('moderated', $closed->status);
    }

    public function testDeletingAQuestionNeedsTheDeleteAbility(): void
    {
        $service = $this->service(allowed: ['question.create', 'question.publish', 'question.delete']);
        $node = $service->create($this->actor(), $this->input());
        $service->publish($this->actor(), $node->id);

        self::assertSame('deleted', $service->delete($this->actor(), $node->id)->status);
    }

    public function testEditingAnUnknownQuestionIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->edit($this->actor(), 'missing', $this->input());
    }

    public function testATitleThatIsTooShortIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new QuestionInput('short', [new ContentBlock('paragraph', ['text' => 'x'])], 'en');
    }

    public function testAQuestionWithoutBlocksIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new QuestionInput('A perfectly fine title', [], 'en');
    }

    public function testAnInvalidLocaleIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new QuestionInput('A perfectly fine title', [new ContentBlock('paragraph', ['text' => 'x'])], 'en_US/../');
    }

    public function testASlugWithUppercaseOrUnderscoresIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        Slug::assertValid('Not_A_Slug');
    }

    public function testSlugDerivationTransliteratesAndCollapses(): void
    {
        self::assertSame('c-vs-c', Slug::fromTitle('C++ vs C#'));
        self::assertSame('uberblick-fur-anfanger', Slug::fromTitle('Überblick für Anfänger'));
    }

    public function testTheLatestRevisionIsReadable(): void
    {
        $service = $this->service();
        $node = $service->create($this->actor(), $this->input());

        $revision = $service->latestRevision($node->id);

        self::assertNotNull($revision);
        self::assertSame('paragraph', $revision['blocks'][0]['type']);
        self::assertSame('I cannot log in.', $revision['blocks'][0]['data']['text']);
    }
}
