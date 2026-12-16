<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Core\Localization\LocaleNegotiator;
use QuestionAnswer\Modules\Search\IndexedDocument;
use QuestionAnswer\Modules\Search\LocaleSearchResult;
use QuestionAnswer\Modules\Search\LocaleTextNormalizer;
use QuestionAnswer\Modules\Search\PerLocaleSearchIndex;
use QuestionAnswer\Modules\Search\SearchRejected;

#[CoversClass(PerLocaleSearchIndex::class)]
#[CoversClass(IndexedDocument::class)]
#[CoversClass(LocaleSearchResult::class)]
final class PerLocaleSearchIndexTest extends TestCase
{
    private PerLocaleSearchIndex $index;

    protected function setUp(): void
    {
        $this->index = new PerLocaleSearchIndex(new LocaleNegotiator());
    }

    public function testIndexesPublishedLocalesSeparatelyWithLanguageAwareNormalization(): void
    {
        $this->index->index(
            id: '10',
            type: 'question',
            title: 'Überprüfung der Straße',
            bodyText: 'Konfiguration für PHP 8.5 auf Shared Hosting.',
            authorId: '1',
            locale: 'de',
        );
        $this->index->index(
            id: '20',
            type: 'question',
            title: 'PHP 8.5 Shared Hosting',
            bodyText: 'Configuration guide in English.',
            authorId: '1',
            locale: 'en',
        );
        $this->index->index(
            id: '30',
            type: 'question',
            title: 'İSTANBUL sunucu ayarı',
            bodyText: 'Iğdır ve şehir bağlantısı.',
            authorId: '1',
            locale: 'tr',
        );

        self::assertSame(['de', 'en', 'tr'], $this->index->indexedLocales());
        self::assertTrue($this->index->isLocaleIndexed('de'));
        self::assertFalse($this->index->isLocaleIndexed('fr'));
        self::assertSame(1, $this->index->countForLocale('de'));

        $germanResult = $this->index->search(
            Actor::anonymous(),
            'ueberpruefung strasse',
            'de',
            ['en', 'de', 'tr'],
            'en'
        );

        self::assertSame('de', $germanResult->requestedLocale);
        self::assertSame('de', $germanResult->resolvedLocale);
        self::assertFalse($germanResult->fallbackUsed);
        self::assertNull($germanResult->fallbackReason);
        self::assertFalse($germanResult->unindexedRequestedLocale);
        self::assertNull($germanResult->disclosure);
        self::assertSame(['de'], $germanResult->searchedLocales);
        self::assertCount(1, $germanResult->page->results);
        self::assertSame('10', $germanResult->page->results[0]['id']);

        $turkishResult = $this->index->search(
            Actor::anonymous(),
            'istanbul igdir',
            'tr',
            ['en', 'de', 'tr'],
            'en'
        );

        self::assertFalse($turkishResult->fallbackUsed);
        self::assertSame('tr', $turkishResult->resolvedLocale);
        self::assertCount(1, $turkishResult->page->results);
        self::assertSame('30', $turkishResult->page->results[0]['id']);
    }

    public function testWalksBoundedFallbackChainWithDisclosureWhenRegionalLocaleIsUnindexed(): void
    {
        $this->index->index(
            id: '100',
            type: 'question',
            title: 'Configuração de cache',
            bodyText: 'Guia de configuração para hospedagem compartilhada.',
            authorId: '1',
            locale: 'pt',
        );
        $this->index->index(
            id: '200',
            type: 'question',
            title: 'Cache configuration',
            bodyText: 'Shared hosting cache guide.',
            authorId: '1',
            locale: 'en',
        );

        // pt-BR is enabled but unindexed -> falls back to pt (language-only) before en (default).
        $result = $this->index->search(
            Actor::anonymous(),
            'configuracao cache',
            'pt-br',
            ['en', 'pt', 'pt-BR'],
            'en'
        );

        self::assertSame('pt-BR', $result->requestedLocale);
        self::assertSame('pt', $result->resolvedLocale);
        self::assertTrue($result->fallbackUsed);
        self::assertSame(LocaleSearchResult::REASON_LOCALE_UNINDEXED, $result->fallbackReason);
        self::assertTrue($result->unindexedRequestedLocale);
        self::assertSame(['pt-BR', 'pt'], $result->searchedLocales);
        self::assertNotNull($result->disclosure);
        self::assertStringContainsString('pt-BR', $result->disclosure);
        self::assertStringContainsString('pt', $result->disclosure);
        self::assertCount(1, $result->page->results);
        self::assertSame('100', $result->page->results[0]['id']);

        $meta = $result->toMetadata();
        self::assertSame('pt-BR', $meta['requestedLocale']);
        self::assertSame('pt', $meta['resolvedLocale']);
        self::assertTrue($meta['fallbackUsed']);
        self::assertTrue($meta['unindexedRequestedLocale']);
    }

    public function testFallsBackToDefaultWithDisclosureWhenRequestedLocaleIsIndexedButHasNoMatches(): void
    {
        $this->index->index(
            id: '10',
            type: 'question',
            title: 'Datenbank Migration',
            bodyText: 'MySQL Anleitung.',
            authorId: '1',
            locale: 'de',
        );
        $this->index->index(
            id: '20',
            type: 'question',
            title: 'OPcache preload baseline',
            bodyText: 'How OPcache works on shared hosting.',
            authorId: '1',
            locale: 'en',
        );

        $result = $this->index->search(
            Actor::anonymous(),
            'opcache preload',
            'de',
            ['en', 'de'],
            'en'
        );

        self::assertSame('de', $result->requestedLocale);
        self::assertSame('en', $result->resolvedLocale);
        self::assertTrue($result->fallbackUsed);
        self::assertSame(LocaleSearchResult::REASON_NO_MATCHES_IN_REQUESTED, $result->fallbackReason);
        self::assertFalse($result->unindexedRequestedLocale);
        self::assertSame(['de', 'en'], $result->searchedLocales);
        self::assertNotNull($result->disclosure);
        self::assertCount(1, $result->page->results);
        self::assertSame('20', $result->page->results[0]['id']);
    }

    public function testUnindexedLocaleNeverReturnsSilentlyEmptyEvenWhenFallbackHasNoMatches(): void
    {
        $this->index->index(
            id: '20',
            type: 'question',
            title: 'English guide',
            bodyText: 'How to configure MySQL and OPcache on shared hosting.',
            authorId: '1',
            locale: 'en',
        );

        $result = $this->index->search(
            Actor::anonymous(),
            'quantum widgets',
            'fr',
            ['en', 'fr'],
            'en'
        );

        self::assertSame([], $result->page->results);
        self::assertSame('fr', $result->requestedLocale);
        self::assertSame('en', $result->resolvedLocale);
        self::assertTrue($result->fallbackUsed);
        self::assertTrue($result->unindexedRequestedLocale);
        self::assertSame(LocaleSearchResult::REASON_LOCALE_UNINDEXED, $result->fallbackReason);
        self::assertNotNull($result->disclosure);
        self::assertNotSame('', $result->disclosure);
    }

    public function testCompletelyEmptyIndexStillDisclosesUnindexedState(): void
    {
        $result = $this->index->search(
            Actor::anonymous(),
            'opcache',
            'de',
            ['en', 'de'],
            'en'
        );

        self::assertSame([], $result->page->results);
        self::assertTrue($result->fallbackUsed);
        self::assertTrue($result->unindexedRequestedLocale);
        self::assertSame(LocaleSearchResult::REASON_NO_INDEXED_LOCALES, $result->fallbackReason);
        self::assertNotNull($result->disclosure);
    }

    public function testPrivateDraftsDoNotLeakOrMakeLocaleAppearIndexedToAnonymousUsers(): void
    {
        $this->index->index(
            id: '50',
            type: 'question',
            title: 'Geheimer Entwurf',
            bodyText: 'Nur für den Autor sichtbar.',
            authorId: '42',
            locale: 'de',
            status: 'draft',
            visibility: 'private',
        );
        $this->index->index(
            id: '60',
            type: 'question',
            title: 'Public English fallback',
            bodyText: 'Visible to everyone.',
            authorId: '1',
            locale: 'en',
        );

        // Anonymous viewer sees de as unindexed (no private-content existence oracle) and falls back.
        $anon = $this->index->search(
            Actor::anonymous(),
            'geheimer entwurf',
            'de',
            ['en', 'de'],
            'en'
        );

        self::assertSame([], $anon->page->results);
        self::assertTrue($anon->unindexedRequestedLocale);
        self::assertTrue($anon->fallbackUsed);
        self::assertNotNull($anon->disclosure);

        // Author 42 can find their own private draft in de without fallback.
        $owner = $this->index->search(
            new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['member']),
            'geheimer entwurf',
            'de',
            ['en', 'de'],
            'en'
        );

        self::assertFalse($owner->unindexedRequestedLocale);
        self::assertFalse($owner->fallbackUsed);
        self::assertCount(1, $owner->page->results);
        self::assertSame('50', $owner->page->results[0]['id']);
    }

    public function testRemovePrunesEmptyLocalePartition(): void
    {
        $this->index->index('1', 'question', 'Hallo Welt', 'Inhalt', '1', 'de');
        self::assertTrue($this->index->isLocaleIndexed('de'));

        $this->index->remove('1', 'de');
        self::assertFalse($this->index->isLocaleIndexed('de'));
        self::assertSame([], $this->index->indexedLocales());
    }

    public function testRejectsInvalidLocaleTagAndOverlongQueryFailClosed(): void
    {
        $this->expectException(SearchRejected::class);

        $this->index->search(
            Actor::anonymous(),
            'valid query',
            '../etc/passwd',
            ['en'],
            'en'
        );
    }

    public function testRejectsOverlongQuery(): void
    {
        $this->expectException(SearchRejected::class);

        $this->index->search(
            Actor::anonymous(),
            str_repeat('a', 201),
            'en',
            ['en'],
            'en'
        );
    }

    public function testRejectsUnsupportedNodeTypeWhenIndexing(): void
    {
        $this->expectException(SearchRejected::class);

        $this->index->index('1', 'comment', null, 'Not searchable', '1', 'en');
    }
}
