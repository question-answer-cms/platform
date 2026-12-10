<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Contract\Cache;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\TaggedCache;

/**
 * The behaviour every `TaggedCache` adapter must share.
 *
 * A subclass supplies an adapter through `createStore()` and empties it through `resetStore()`.
 * Because the suite creates a store repeatedly, an adapter backed by durable storage must return
 * the *same underlying storage* each time; the in-memory adapter returns one shared instance.
 *
 * The tests are written against the contract, not against one implementation: they never assume a
 * particular storage format, and they use short TTLs with real sleeps only where time behaviour is
 * the thing under test.
 */
abstract class CacheStoreContractTestCase extends TestCase
{
    abstract protected function createStore(): TaggedCache;

    abstract protected function resetStore(): void;

    protected function setUp(): void
    {
        $this->resetStore();
    }

    private function store(): TaggedCache
    {
        return $this->createStore();
    }

    public function testAMissingKeyReturnsTheDefault(): void
    {
        self::assertNull($this->store()->get('page:missing'));
        self::assertSame('fallback', $this->store()->get('page:missing', 'fallback'));
    }

    public function testAStoredValueIsReturned(): void
    {
        self::assertTrue($this->store()->set('page:one', 'hello', 60));

        self::assertSame('hello', $this->store()->get('page:one'));
    }

    public function testAStoredValueReplacesThePreviousOne(): void
    {
        $store = $this->store();
        $store->set('page:one', 'first', 60);
        $store->set('page:one', 'second', 60);

        self::assertSame('second', $this->store()->get('page:one'));
    }

    public function testHasReportsPresence(): void
    {
        self::assertFalse($this->store()->has('page:one'));

        $this->store()->set('page:one', 'value', 60);

        self::assertTrue($this->store()->has('page:one'));
    }

    public function testDeleteRemovesTheEntry(): void
    {
        $store = $this->store();
        $store->set('page:one', 'value', 60);

        self::assertTrue($store->delete('page:one'));
        self::assertFalse($store->has('page:one'));
        self::assertNull($this->store()->get('page:one'));
    }

    public function testDeletingAMissingKeyIsFalse(): void
    {
        self::assertFalse($this->store()->delete('page:absent'));
    }

    public function testANonPositiveTtlIsRefused(): void
    {
        self::assertFalse($this->store()->set('page:one', 'value', 0));
        self::assertFalse($this->store()->set('page:one', 'value', -5));
        self::assertFalse($this->store()->has('page:one'), 'a refused write must not store anything');
    }

    public function testAnEntryExpiresAfterItsTtl(): void
    {
        $store = $this->store();
        $store->setWithTags('page:short', 'value', 1, []);

        self::assertSame('value', $store->get('page:short'));

        sleep(2);

        self::assertNull($this->store()->get('page:short'));
        self::assertFalse($this->store()->has('page:short'));
    }

    public function testAnEntryIsStillServedInsideItsStaleWindow(): void
    {
        $store = $this->store();

        // Fresh for 1 second, stale-serveable for 30 more.
        $store->setWithTags('page:stale', 'value', 1, ['questions'], 30);

        sleep(2);

        self::assertSame(
            'value',
            $this->store()->get('page:stale'),
            'a stale entry is served while a refresh runs; that is the point of the stale window'
        );
    }

    public function testInvalidatingATagRetiresEveryEntryCarryingIt(): void
    {
        $store = $this->store();
        $store->setWithTags('page:a', 'a', 60, ['questions']);
        $store->setWithTags('page:b', 'b', 60, ['questions']);

        $store->invalidateTags(['questions']);

        self::assertNull($this->store()->get('page:a'));
        self::assertNull($this->store()->get('page:b'));
    }

    public function testInvalidatingOneTagLeavesOtherEntriesAlone(): void
    {
        $store = $this->store();
        $store->setWithTags('page:questions', 'q', 60, ['questions']);
        $store->setWithTags('page:tag', 't', 60, ['tags']);

        $store->invalidateTags(['questions']);

        self::assertNull($this->store()->get('page:questions'));
        self::assertSame('t', $this->store()->get('page:tag'));
    }

    public function testTwoTagsAreInvalidatedInOneCall(): void
    {
        $store = $this->store();
        $store->setWithTags('page:a', 'a', 60, ['question:42']);
        $store->setWithTags('page:b', 'b', 60, ['tag:php']);

        $store->invalidateTags(['question:42', 'tag:php']);

        self::assertNull($this->store()->get('page:a'));
        self::assertNull($this->store()->get('page:b'));
    }

    public function testAnEntryCarryingTwoTagsIsRetiredByEitherOne(): void
    {
        $store = $this->store();
        $store->setWithTags('page:a', 'a', 60, ['question:42', 'tag:php']);

        $store->invalidateTags(['tag:php']);

        self::assertNull(
            $this->store()->get('page:a'),
            'retiring any one of an entry\'s tags must retire the entry'
        );
    }

    public function testAHiddenResourceIsNeverServedAfterItsVisibilityTagIsInvalidated(): void
    {
        $store = $this->store();

        // The page was rendered for a visitor who could see an unpublished question.
        $store->setWithTags('page:q42', 'draft-rendering', 3600, ['question:42', 'visibility:private'], 3600);

        self::assertSame('draft-rendering', $this->store()->get('page:q42'));

        // The question is published. The visibility tag retires every rendering made under the old
        // visibility, so a stale private rendering cannot be served as if it were public.
        $store->invalidateTags(['visibility:private']);

        self::assertNull(
            $this->store()->get('page:q42'),
            'a stale rendering of a hidden resource must never be served'
        );
    }

    public function testInvalidatingOneTagLeavesUnrelatedEntriesOnDiskAndReadable(): void
    {
        $store = $this->store();
        $store->setWithTags('page:questions', 'q', 60, ['question:42']);
        $store->setWithTags('page:tags', 't', 60, ['tag:php']);

        $store->invalidateTags(['question:42']);

        self::assertSame('t', $this->store()->get('page:tags'));
        self::assertTrue($this->store()->has('page:tags'));
    }

    public function testAnEntryRewrittenAfterInvalidationIsServedAgain(): void
    {
        $store = $this->store();
        $store->setWithTags('page:a', 'old', 60, ['questions']);
        $store->invalidateTags(['questions']);

        $store->setWithTags('page:a', 'new', 60, ['questions']);

        self::assertSame('new', $this->store()->get('page:a'));
    }

    public function testComplexValuesRoundTrip(): void
    {
        $value = ['title' => 'Question', 'nested' => ['ids' => [1, 2, 3]], 'flag' => false];

        $this->store()->set('page:complex', $value, 60);

        self::assertSame($value, $this->store()->get('page:complex'));
    }

    public function testAnInvalidKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store()->set('page with a space', 'value', 60);
    }

    public function testANegativeOrZeroTtlIsRefusedForTaggedWrites(): void
    {
        self::assertFalse($this->store()->setWithTags('page:one', 'value', 0, ['questions']));
    }
}
