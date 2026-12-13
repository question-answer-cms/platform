<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Taxonomy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Taxonomy\QuestionPage;
use QuestionAnswer\Modules\Taxonomy\TaxonomyInput;
use QuestionAnswer\Modules\Taxonomy\TaxonomyRejected;
use QuestionAnswer\Modules\Taxonomy\TaxonomyService;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;
use QuestionAnswer\Tests\Support\Taxonomy\InMemoryTaxonomyStore;

#[CoversClass(TaxonomyService::class)]
#[CoversClass(TaxonomyInput::class)]
#[CoversClass(QuestionPage::class)]
#[CoversClass(TaxonomyRejected::class)]
final class TaxonomyServiceTest extends TestCase
{
    private InMemoryTaxonomyStore $store;

    private RecordingAuthorizer $authorizer;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    private ?ResourceChange $lastChange = null;

    protected function setUp(): void
    {
        $this->store = new InMemoryTaxonomyStore();
        $this->authorizer = new RecordingAuthorizer([
            'topic.create', 'topic.attach', 'collection.create', 'collection.edit',
        ]);
    }

    /**
     * @param list<string> $allowed
     */
    private function service(array $allowed = ['topic.create', 'topic.attach', 'collection.create', 'collection.edit']): TaxonomyService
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

        $bus = new class ($this) implements InvalidationBus {
            public function __construct(private readonly TaxonomyServiceTest $test)
            {
            }

            public function publish(ResourceChange $change): void
            {
                $this->test->record($change);
            }
        };

        return new TaxonomyService($this->store, $this->authorizer, $transactions, $bus);
    }

    public function record(ResourceChange $change): void
    {
        $this->changes[] = $change;
        $this->lastChange = $change;
    }

    private function lastChange(): ResourceChange
    {
        self::assertNotNull($this->lastChange, 'a change should have been published');

        return $this->lastChange;
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['editor']);
    }

    public function testATopicIsCreatedWithADerivedSlug(): void
    {
        $id = $this->service()->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        self::assertSame('password-reset', $this->store->slugOf($id));
    }

    public function testAnExplicitSlugIsValidated(): void
    {
        $this->expectException(TaxonomyRejected::class);

        $this->service()->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en', 'Not A Slug'));
    }

    public function testASecondTopicWithTheSameNameGetsASuffix(): void
    {
        $service = $this->service();

        $first = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));
        $second = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        self::assertNotSame($this->store->slugOf($first), $this->store->slugOf($second));
        self::assertStringEndsWith('-2', (string) $this->store->slugOf($second));
    }

    public function testTheSameSlugIsAllowedInAnotherLocale(): void
    {
        $service = $this->service();

        $service->createTopic($this->actor(), new TaxonomyInput('Passwort', 'de', 'password-reset'));
        $english = $service->createTopic($this->actor(), new TaxonomyInput('Password', 'en', 'password-reset'));

        self::assertSame('password-reset', $this->store->slugOf($english));
    }

    public function testCreatingATopicIsAuthorised(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: ['topic.attach'])->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));
    }

    public function testTopicCreationPublishesAChange(): void
    {
        $id = $this->service()->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'de'));

        self::assertCount(1, $this->changes);
        $change = $this->lastChange();
        self::assertSame('topic', $change->resourceType);
        self::assertSame($id, $change->resourceId);
        self::assertSame(['de'], $change->locales);
    }

    public function testAQuestionIsAttachedAndTheTopicInvalidated(): void
    {
        $service = $this->service();
        $topicId = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));
        $this->changes = [];
        $this->store->published['1001'] = true;

        $service->attachQuestion($this->actor(), $topicId, '1001');

        self::assertSame(1, $this->store->questionCountInTopic($topicId));
        $change = $this->lastChange();
        self::assertSame('topic', $change->resourceType);
        self::assertSame('questions', $change->changedFields[0]);
    }

    public function testAttachingToAnUnknownTopicIsRefused(): void
    {
        $this->expectException(TaxonomyRejected::class);

        $this->service()->attachQuestion($this->actor(), 'missing', '1001');
    }

    public function testACollectionIsCreatedAndQuestionsAdded(): void
    {
        $service = $this->service();
        $collectionId = $service->createCollection($this->actor(), new TaxonomyInput('Getting Started', 'en'));

        $service->addToCollection($this->actor(), $collectionId, '1001', 3);

        self::assertSame(['1001' => 3], $this->store->collectionPositions($collectionId));
    }

    public function testAddingToAnUnknownCollectionIsRefused(): void
    {
        $this->expectException(TaxonomyRejected::class);

        $this->service()->addToCollection($this->actor(), 'missing', '1001');
    }

    public function testAnOutOfRangePositionIsRefused(): void
    {
        $service = $this->service();
        $collectionId = $service->createCollection($this->actor(), new TaxonomyInput('Getting Started', 'en'));

        $this->expectException(TaxonomyRejected::class);

        $service->addToCollection($this->actor(), $collectionId, '1001', -1);
    }

    public function testTheTopicListingPaginatesByKeyset(): void
    {
        $service = $this->service();
        $topicId = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        foreach (['1001', '1002', '1003', '1004', '1005'] as $questionId) {
            $this->store->published[$questionId] = true;
            $service->attachQuestion($this->actor(), $topicId, $questionId);
        }

        $first = $service->questionsInTopic($topicId, null, 2);

        self::assertSame(['1001', '1002'], $first->questionIds);
        self::assertSame('1002', $first->nextCursor);

        $second = $service->questionsInTopic($topicId, $first->nextCursor, 2);

        self::assertSame(['1003', '1004'], $second->questionIds);

        $third = $service->questionsInTopic($topicId, $second->nextCursor, 2);

        self::assertSame(['1005'], $third->questionIds);
        self::assertNull($third->nextCursor);
    }

    public function testUnpublishedQuestionsAreNotListed(): void
    {
        $service = $this->service();
        $topicId = $service->createTopic($this->actor(), new TaxonomyInput('Password Reset', 'en'));

        $this->store->published['1001'] = true;
        $this->store->published['1002'] = false;

        $service->attachQuestion($this->actor(), $topicId, '1001');
        $service->attachQuestion($this->actor(), $topicId, '1002');

        $page = $service->questionsInTopic($topicId, null, 10);

        self::assertSame(['1001'], $page->questionIds);
        self::assertSame(1, $service->questionCount($topicId));
    }

    public function testTheListingOfAnUnknownTopicIsRefused(): void
    {
        $this->expectException(TaxonomyRejected::class);

        $this->service()->questionsInTopic('missing');
    }

    public function testSlugDerivationMapsAccents(): void
    {
        self::assertSame('uberblick-fur-anfanger', TaxonomyInput::slugFrom('Überblick für Anfänger'));
    }
}
