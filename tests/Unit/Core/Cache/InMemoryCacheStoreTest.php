<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Core\Cache\InMemoryCacheStore;
use QuestionAnswer\Tests\Contract\Cache\CacheStoreContractTestCase;

#[CoversClass(InMemoryCacheStore::class)]
#[CoversClass(\QuestionAnswer\Core\Cache\CacheKey::class)]
final class InMemoryCacheStoreTest extends CacheStoreContractTestCase
{
    private ?InMemoryCacheStore $store = null;

    protected function createStore(): TaggedCache
    {
        return $this->shared();
    }

    protected function resetStore(): void
    {
        $this->shared()->clear();
    }

    private function shared(): InMemoryCacheStore
    {
        return $this->store ??= new InMemoryCacheStore();
    }

    public function testClearRemovesEverything(): void
    {
        $store = $this->shared();
        $store->set('page:one', 'a', 60);
        $store->setWithTags('page:two', 'b', 60, ['questions']);

        $store->clear();

        self::assertNull($store->get('page:one'));
        self::assertNull($store->get('page:two'));
        self::assertSame(0, $store->count());
    }

    public function testCountIgnoresExpiredEntries(): void
    {
        $store = $this->shared();
        $store->set('page:live', 'a', 60);
        $store->setWithTags('page:dead', 'b', 1, []);

        self::assertSame(2, $store->count());

        sleep(2);

        self::assertSame(1, $store->count());
    }

    public function testIsStaleReportsTheStaleWindowOnly(): void
    {
        $store = $this->shared();
        $store->setWithTags('page:fresh', 'a', 60, []);
        $store->setWithTags('page:stale', 'b', 1, ['questions'], 30);

        self::assertFalse($store->isStale('page:fresh'));
        self::assertFalse($store->isStale('page:stale'), 'still fresh');

        sleep(2);

        self::assertTrue($store->isStale('page:stale'));
        self::assertSame('b', $store->get('page:stale'), 'a stale entry is still served');
        self::assertFalse($store->isStale('page:absent'));
    }

    public function testTheStoreKeepsIndependentInstancesSeparate(): void
    {
        $first = new InMemoryCacheStore();
        $second = new InMemoryCacheStore();

        $first->set('page:one', 'a', 60);

        self::assertSame('a', $first->get('page:one'));
        self::assertNull($second->get('page:one'));
    }
}
