<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Modules\Api\ApiProblemException;
use QuestionAnswer\Modules\Api\CursorPaginator;
use QuestionAnswer\Modules\Api\ListQueryParameters;
use QuestionAnswer\Modules\Api\OpaqueCursor;

/**
 * Verifies API-003: opaque cursor pagination stability while content is added,
 * bounded page sizes (1..100, default 20), documented filters, 400 RFC 9457
 * responses for invalid cursors/limits/filters, and OpenAPI parameter documentation.
 */
final class PaginationAndFiltersTest extends TestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private function seedItems(): array
    {
        return [
            [
                'id' => 'q-105',
                'created_at' => '2026-12-16T10:05:00Z',
                'locale' => 'en',
                'status' => 'answered',
                'answered' => true,
                'topics' => ['php', 'cache'],
            ],
            [
                'id' => 'q-104',
                'created_at' => '2026-12-16T10:04:00Z',
                'locale' => 'en',
                'status' => 'open',
                'answered' => false,
                'topics' => ['php'],
            ],
            [
                'id' => 'q-103',
                'created_at' => '2026-12-16T10:04:00Z', // tie on created_at with q-104
                'locale' => 'de',
                'status' => 'open',
                'answered' => false,
                'topics' => ['i18n'],
            ],
            [
                'id' => 'q-102',
                'created_at' => '2026-12-15T09:00:00Z',
                'locale' => 'en',
                'status' => 'closed',
                'answered' => true,
                'topics' => ['php'],
            ],
            [
                'id' => 'q-101',
                'created_at' => '2026-12-14T08:00:00Z',
                'locale' => 'en',
                'status' => 'open',
                'answered' => false,
                'topics' => ['security'],
            ],
        ];
    }

    public function testCursorPagesStayStableWhileNewContentIsAdded(): void
    {
        $paginator = new CursorPaginator();
        $items = $this->seedItems();

        // Fetch page 1 with limit=2 -> [q-105, q-104]
        $params1 = ListQueryParameters::fromRequest(new Request('GET', '/api/v1/questions', query: ['limit' => '2']));
        $page1 = $paginator->paginate($items, $params1);

        self::assertCount(2, $page1->items);
        self::assertSame(['q-105', 'q-104'], array_column($page1->items, 'id'));
        self::assertTrue($page1->hasMore);
        self::assertNotNull($page1->nextCursor);

        // Insert two brand-new items at the top of the dataset before fetching page 2.
        $items[] = [
            'id' => 'q-107',
            'created_at' => '2026-12-16T12:00:00Z',
            'locale' => 'en',
            'status' => 'open',
            'answered' => false,
            'topics' => ['php'],
        ];
        $items[] = [
            'id' => 'q-106',
            'created_at' => '2026-12-16T11:00:00Z',
            'locale' => 'en',
            'status' => 'open',
            'answered' => false,
            'topics' => ['php'],
        ];

        // Page 2 using page 1's cursor must return [q-103, q-102] with zero duplicates or skips.
        $params2 = ListQueryParameters::fromRequest(new Request('GET', '/api/v1/questions', query: [
            'limit' => '2',
            'cursor' => $page1->nextCursor,
        ]));
        $page2 = $paginator->paginate($items, $params2);

        self::assertSame(['q-103', 'q-102'], array_column($page2->items, 'id'));
        self::assertTrue($page2->hasMore);
        self::assertNotNull($page2->nextCursor);

        // Page 3 returns final item [q-101] with hasMore=false and nextCursor=null.
        $params3 = ListQueryParameters::fromRequest(new Request('GET', '/api/v1/questions', query: [
            'limit' => '2',
            'cursor' => $page2->nextCursor,
        ]));
        $page3 = $paginator->paginate($items, $params3);

        self::assertSame(['q-101'], array_column($page3->items, 'id'));
        self::assertFalse($page3->hasMore);
        self::assertNull($page3->nextCursor);
    }

    public function testFiltersByTopicStatusAnsweredLocaleAndSince(): void
    {
        $paginator = new CursorPaginator();
        $items = $this->seedItems();

        $params = ListQueryParameters::fromRequest(new Request('GET', '/api/v1/questions', query: [
            'topic' => 'php',
            'status' => 'answered',
            'answered' => 'true',
            'locale' => 'en',
            'since' => '2026-12-16',
        ]));

        $page = $paginator->paginate($items, $params);
        self::assertSame(['q-105'], array_column($page->items, 'id'));
        self::assertFalse($page->hasMore);
        self::assertSame(20, $page->limit);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCursorProvider(): iterable
    {
        yield 'empty cursor' => [''];
        yield 'invalid base64 chars' => ['not valid!@#'];
        yield 'valid base64 non-json' => [rtrim(base64_encode('not-json'), '=')];
        yield 'wrong version' => [rtrim(base64_encode('{"v":2,"s":"2026-12-16","i":"q-1"}'), '=')];
        yield 'missing id' => [rtrim(base64_encode('{"v":1,"s":"2026-12-16"}'), '=')];
        yield 'oversized cursor' => [str_repeat('a', 600)];
    }

    #[DataProvider('invalidCursorProvider')]
    public function testInvalidCursorReturns400ProblemDocument(string $badCursor): void
    {
        try {
            ListQueryParameters::fromRequest(new Request('GET', '/api/v1/questions', query: ['cursor' => $badCursor]));
            self::fail('Invalid cursor must throw 400 ApiProblemException.');
        } catch (ApiProblemException $e) {
            self::assertSame(400, $e->problem->status);
            self::assertSame('urn:question-answer:problem:invalid-cursor', $e->problem->type);
            $response = $e->problem->toResponse();
            self::assertSame(400, $response->status);
            self::assertSame('application/problem+json; charset=utf-8', $response->headers['Content-Type'] ?? null);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidQueryBoundsProvider(): iterable
    {
        yield 'limit zero' => [['limit' => '0'], 'urn:question-answer:problem:invalid-limit'];
        yield 'limit negative' => [['limit' => '-5'], 'urn:question-answer:problem:invalid-limit'];
        yield 'limit over max 100' => [['limit' => '101'], 'urn:question-answer:problem:invalid-limit'];
        yield 'limit non-numeric' => [['limit' => 'ten'], 'urn:question-answer:problem:invalid-limit'];
        yield 'invalid status' => [['status' => 'deleted'], 'urn:question-answer:problem:invalid-filter'];
        yield 'invalid answered' => [['answered' => 'maybe'], 'urn:question-answer:problem:invalid-filter'];
        yield 'invalid since date' => [['since' => '12/16/2026'], 'urn:question-answer:problem:invalid-filter'];
        yield 'invalid topic slug' => [['topic' => 'Bad Topic!'], 'urn:question-answer:problem:invalid-filter'];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('invalidQueryBoundsProvider')]
    public function testOutOfBoundsLimitAndInvalidFiltersReturn400(array $query, string $expectedType): void
    {
        try {
            ListQueryParameters::fromRequest(new Request('GET', '/api/v1/questions', query: $query));
            self::fail('Invalid limit or filter must fail with 400.');
        } catch (ApiProblemException $e) {
            self::assertSame(400, $e->problem->status);
            self::assertSame($expectedType, $e->problem->type);
        }
    }

    public function testOpaqueCursorRoundTripsAndOpenApiDocumentsBounds(): void
    {
        $encoded = (new OpaqueCursor('2026-12-16T10:04:00Z', 'q-104'))->encode();
        $decoded = OpaqueCursor::decode($encoded);
        self::assertSame('2026-12-16T10:04:00Z', $decoded->sortKey);
        self::assertSame('q-104', $decoded->id);

        $raw = file_get_contents(dirname(__DIR__, 3) . '/docs/api/openapi-v1.json');
        self::assertIsString($raw);
        $doc = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        self::assertArrayHasKey('CursorParam', $doc['components']['parameters']);
        self::assertArrayHasKey('LimitParam', $doc['components']['parameters']);
        self::assertSame(1, $doc['components']['parameters']['LimitParam']['schema']['minimum']);
        self::assertSame(100, $doc['components']['parameters']['LimitParam']['schema']['maximum']);
    }
}
