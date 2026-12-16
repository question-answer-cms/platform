<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Core\Localization\LocaleNegotiator;
use QuestionAnswer\Modules\Search\LocaleSearchResult;
use QuestionAnswer\Modules\Search\LocalizedSearchService;
use QuestionAnswer\Modules\Search\SearchQuery;
use QuestionAnswer\Modules\Search\SearchRejected;
use QuestionAnswer\Modules\Search\SearchService;

#[CoversClass(LocalizedSearchService::class)]
#[CoversClass(SearchQuery::class)]
final class LocalizedSearchServiceTest extends TestCase
{
    public function testSearchesRequestedLocaleWithNormalizedQueryAndLocaleSqlFilter(): void
    {
        $capturedSql = [];
        $connection = $this->makeConnection(
            indexedLocales: ['de' => true, 'en' => true],
            resultsByLocale: [
                'de' => [
                    [
                        'id' => '101',
                        'type' => 'question',
                        'title' => 'Überprüfung der Straße',
                        'body_text' => 'Anleitung für PHP 8.5.',
                        'author_id' => '1',
                        'locale' => 'de',
                        'visibility' => 'public',
                        'status' => 'published',
                        'score' => 5,
                        'answer_count' => 1,
                        'created_at' => '2026-12-01 10:00:00',
                        'relevance' => 4,
                    ],
                ],
            ],
            capturedSql: $capturedSql,
        );

        $service = new LocalizedSearchService(
            $connection,
            new SearchService($connection),
            new LocaleNegotiator(),
        );

        $result = $service->search(
            Actor::anonymous(),
            new SearchQuery('Überprüfung Straße'),
            'de',
            ['en', 'de'],
            'en',
        );

        self::assertSame('de', $result->requestedLocale);
        self::assertSame('de', $result->resolvedLocale);
        self::assertFalse($result->fallbackUsed);
        self::assertFalse($result->unindexedRequestedLocale);
        self::assertNull($result->disclosure);
        self::assertCount(1, $result->page->results);
        self::assertSame('101', $result->page->results[0]['id']);

        self::assertNotEmpty($capturedSql);
        self::assertStringContainsString('locale = ?', $capturedSql[0]['sql']);
        self::assertContains('ueberpruefung strasse', $capturedSql[0]['params']);
        self::assertContains('de', $capturedSql[0]['params']);
    }

    public function testUnindexedLocaleFallsBackToDefaultWithDisclosure(): void
    {
        $capturedSql = [];
        $connection = $this->makeConnection(
            indexedLocales: ['de' => false, 'en' => true],
            resultsByLocale: [
                'en' => [
                    [
                        'id' => '202',
                        'type' => 'question',
                        'title' => 'Cache invalidation',
                        'body_text' => 'Tag-based cache invalidation.',
                        'author_id' => '1',
                        'locale' => 'en',
                        'visibility' => 'public',
                        'status' => 'published',
                        'score' => 3,
                        'answer_count' => 0,
                        'created_at' => '2026-12-02 10:00:00',
                        'relevance' => 3,
                    ],
                ],
            ],
            capturedSql: $capturedSql,
        );

        $service = new LocalizedSearchService(
            $connection,
            new SearchService($connection),
            new LocaleNegotiator(),
        );

        $result = $service->search(
            Actor::anonymous(),
            new SearchQuery('cache invalidation'),
            'de',
            ['en', 'de'],
            'en',
        );

        self::assertSame('de', $result->requestedLocale);
        self::assertSame('en', $result->resolvedLocale);
        self::assertTrue($result->fallbackUsed);
        self::assertTrue($result->unindexedRequestedLocale);
        self::assertSame(LocaleSearchResult::REASON_LOCALE_UNINDEXED, $result->fallbackReason);
        self::assertSame(['de', 'en'], $result->searchedLocales);
        self::assertNotNull($result->disclosure);
        self::assertCount(1, $result->page->results);
        self::assertSame('202', $result->page->results[0]['id']);
    }

    public function testUnindexedLocaleWithNoFallbackMatchesStillDisclosesInsteadOfSilentEmpty(): void
    {
        $capturedSql = [];
        $connection = $this->makeConnection(
            indexedLocales: ['fr' => false, 'en' => true],
            resultsByLocale: ['en' => []],
            capturedSql: $capturedSql,
        );

        $service = new LocalizedSearchService(
            $connection,
            new SearchService($connection),
            new LocaleNegotiator(),
        );

        $result = $service->search(
            Actor::anonymous(),
            new SearchQuery('nonexistent term'),
            'fr',
            ['en', 'fr'],
            'en',
        );

        self::assertSame([], $result->page->results);
        self::assertTrue($result->fallbackUsed);
        self::assertTrue($result->unindexedRequestedLocale);
        self::assertSame(LocaleSearchResult::REASON_LOCALE_UNINDEXED, $result->fallbackReason);
        self::assertNotNull($result->disclosure);
    }

    public function testIndexedLocaleWithZeroMatchesFallsBackWithNoMatchesReason(): void
    {
        $capturedSql = [];
        $connection = $this->makeConnection(
            indexedLocales: ['de' => true, 'en' => true],
            resultsByLocale: [
                'de' => [],
                'en' => [
                    [
                        'id' => '303',
                        'type' => 'question',
                        'title' => 'Passkey login',
                        'body_text' => 'WebAuthn FIDO2 setup.',
                        'author_id' => '1',
                        'locale' => 'en',
                        'visibility' => 'public',
                        'status' => 'published',
                        'score' => 2,
                        'answer_count' => 1,
                        'created_at' => '2026-12-03 10:00:00',
                        'relevance' => 3,
                    ],
                ],
            ],
            capturedSql: $capturedSql,
        );

        $service = new LocalizedSearchService(
            $connection,
            new SearchService($connection),
            new LocaleNegotiator(),
        );

        $result = $service->search(
            Actor::anonymous(),
            new SearchQuery('passkey login'),
            'de',
            ['en', 'de'],
            'en',
        );

        self::assertSame('en', $result->resolvedLocale);
        self::assertTrue($result->fallbackUsed);
        self::assertFalse($result->unindexedRequestedLocale);
        self::assertSame(LocaleSearchResult::REASON_NO_MATCHES_IN_REQUESTED, $result->fallbackReason);
        self::assertNotNull($result->disclosure);
        self::assertCount(1, $result->page->results);
    }

    public function testSearchQueryRejectsInvalidLocaleFilterFailClosed(): void
    {
        $this->expectException(SearchRejected::class);

        new SearchQuery('opcache', locale: 'invalid_locale!');
    }

    /**
     * @param array<string, bool>                      $indexedLocales
     * @param array<string, list<array<string, mixed>>> $resultsByLocale
     * @param list<array{sql: string, params: array<int|string, mixed>}> $capturedSql
     */
    private function makeConnection(
        array $indexedLocales,
        array $resultsByLocale,
        array &$capturedSql,
    ): Connection {
        return new class ($indexedLocales, $resultsByLocale, $capturedSql) implements Connection {
            /**
             * @param array<string, bool>                                        $indexedLocales
             * @param array<string, list<array<string, mixed>>>                  $resultsByLocale
             * @param list<array{sql: string, params: array<int|string, mixed>}> $capturedSql
             */
            public function __construct(
                private readonly array $indexedLocales,
                private readonly array $resultsByLocale,
                private array &$capturedSql,
            ) {
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                $locale = isset($params[0]) && is_string($params[0]) ? $params[0] : '';

                return ($this->indexedLocales[$locale] ?? false) ? ['indexed' => 1] : null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                $this->capturedSql[] = ['sql' => $sql, 'params' => $params];

                // Extract the bound locale parameter (last param when no other filters are set).
                foreach ($this->resultsByLocale as $locale => $rows) {
                    if (in_array($locale, $params, true)) {
                        return $rows;
                    }
                }

                return [];
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };
    }
}
