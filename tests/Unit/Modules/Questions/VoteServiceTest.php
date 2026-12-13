<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Questions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\VoteService;
use QuestionAnswer\Tests\Support\Content\InMemoryVoteStore;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

#[CoversClass(VoteService::class)]
final class VoteServiceTest extends TestCase
{
    private InMemoryVoteStore $store;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryVoteStore();
        $this->store->node('q1', '42'); // authored by user 42
        $this->store->answer('a1', 'q1', '42');
        $this->store->answer('a2', 'q1', '7');
    }

    /**
     * @param list<string> $allowed
     */
    private function service(array $allowed = ['vote.cast', 'answer.accept']): VoteService
    {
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

        return new VoteService($this->store, new RecordingAuthorizer($allowed), $transactions, $bus);
    }

    private function actor(string $userId = '7'): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    public function testAnUpvoteChangesTheScoreOnce(): void
    {
        $service = $this->service();

        self::assertSame(1, $service->vote($this->actor(), 'a1', 1));
        self::assertCount(1, $this->changes);
        self::assertSame(['score'], $this->changes[0]->changedFields);
    }

    public function testRepeatingTheSameVoteDoesNotChangeTheScore(): void
    {
        $service = $this->service();

        $service->vote($this->actor(), 'a1', 1);

        self::assertSame(1, $service->vote($this->actor(), 'a1', 1), 'a duplicate vote is a no-op');
        self::assertCount(1, $this->changes, 'no change is published for a duplicate');
    }

    public function testChangingAVoteMovesTheScoreByTheDifference(): void
    {
        $service = $this->service();
        $service->vote($this->actor(), 'a1', 1);

        self::assertSame(-1, $service->vote($this->actor(), 'a1', -1));
    }

    public function testAVoteForYourOwnContentIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('your own content');

        $this->service()->vote($this->actor('42'), 'q1', 1);
    }

    public function testAnAnonymousActorCannotVote(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->vote(Actor::anonymous(), 'a1', 1);
    }

    public function testAnInvalidVoteValueIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->vote($this->actor(), 'a1', 5);
    }

    public function testVotingOnUnknownContentIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->vote($this->actor(), 'missing', 1);
    }

    public function testVotingIsAuthorised(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: [])->vote($this->actor(), 'a1', 1);
    }

    public function testTheAskerAcceptsAnAnswer(): void
    {
        $service = $this->service();

        $service->accept($this->actor('42'), 'q1', 'a2');

        self::assertSame('a2', $service->acceptedAnswer('q1'));
    }

    public function testAcceptingAnotherAnswerReplacesTheFirst(): void
    {
        $service = $this->service();
        $service->accept($this->actor('42'), 'q1', 'a2');

        $service->accept($this->actor('42'), 'q1', 'a1');

        self::assertSame('a1', $service->acceptedAnswer('q1'), 'a question has one accepted answer');
    }

    public function testOnlyTheAskerCanAccept(): void
    {
        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('only the person who asked');

        $this->service()->accept($this->actor('7'), 'q1', 'a2');
    }

    public function testAnAnswerFromAnotherQuestionCannotBeAccepted(): void
    {
        $this->store->node('q2', '42');
        $this->store->answer('a3', 'q2', '9');

        $this->expectException(QuestionRejected::class);

        $this->service()->accept($this->actor('42'), 'q1', 'a3');
    }

    public function testUnacceptingClearsTheMark(): void
    {
        $service = $this->service();
        $service->accept($this->actor('42'), 'q1', 'a2');

        $service->unaccept($this->actor('42'), 'q1');

        self::assertNull($service->acceptedAnswer('q1'));
    }

    public function testUnacceptWithoutAnAcceptedAnswerIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);
        $this->expectExceptionMessage('no accepted answer');

        $this->service()->unaccept($this->actor('42'), 'q1');
    }
}
