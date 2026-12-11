<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Cache\HttpCacheHeaders;
use QuestionAnswer\Core\Cache\HttpConditional;

#[CoversClass(HttpCacheHeaders::class)]
#[CoversClass(HttpConditional::class)]
final class HttpCacheHeadersTest extends TestCase
{
    private HttpCacheHeaders $headers;

    private HttpConditional $conditional;

    protected function setUp(): void
    {
        $this->headers = new HttpCacheHeaders();
        $this->conditional = new HttpConditional();
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method = 'GET', array $headers = []): Request
    {
        return new Request(method: $method, path: '/questions/42', headers: $headers);
    }

    public function testAPublicResponseCarriesAStrongEtag(): void
    {
        $headers = $this->headers->forPublic('<html>page</html>', 1_700_000_000, 60);

        self::assertArrayHasKey('ETag', $headers);
        self::assertStringStartsWith('"', $headers['ETag']);
        self::assertStringEndsWith('"', $headers['ETag']);
        self::assertStringNotContainsString('W/', $headers['ETag'], 'a strong validator must not be marked weak');
    }

    public function testTheEtagIsStableAndChangesWithTheBody(): void
    {
        self::assertSame(
            $this->headers->etagFor('<html>page</html>'),
            $this->headers->etagFor('<html>page</html>')
        );
        self::assertNotSame(
            $this->headers->etagFor('<html>page</html>'),
            $this->headers->etagFor('<html>page!</html>')
        );
    }

    public function testAPublicResponseCarriesLastModifiedAndPublicCacheControl(): void
    {
        $headers = $this->headers->forPublic('<html></html>', 1_700_000_000, 120);

        self::assertSame('Tue, 14 Nov 2023 22:13:20 GMT', $headers['Last-Modified']);
        self::assertSame('public, max-age=120', $headers['Cache-Control']);
        self::assertSame('Accept-Encoding', $headers['Vary'], 'a shared cache must not confuse encodings');
    }

    public function testANegativeMaxAgeIsClampedToZero(): void
    {
        self::assertSame('public, max-age=0', $this->headers->forPublic('x', null, -5)['Cache-Control']);
    }

    public function testAMissingLastModifiedIsOmitted(): void
    {
        self::assertArrayNotHasKey('Last-Modified', $this->headers->forPublic('x', null, 60));
    }

    public function testAPrivateResponseIsNoStoreAndVariesByCookie(): void
    {
        $headers = $this->headers->forPrivate();

        self::assertSame('private, no-store, max-age=0', $headers['Cache-Control']);
        self::assertSame('Cookie', $headers['Vary']);
    }

    public function testAPrivateResponseHasNoEtag(): void
    {
        self::assertArrayNotHasKey('ETag', $this->headers->forPrivate());
        self::assertArrayNotHasKey('Last-Modified', $this->headers->forPrivate());
    }

    public function testAMatchingEtagAnswersNotModified(): void
    {
        $etag = $this->headers->etagFor('<html></html>');

        $response = $this->conditional->notModified(
            $this->request('GET', ['if-none-match' => $etag]),
            $etag,
            1_700_000_000,
            'public, max-age=60'
        );

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(304, $response->status);
        self::assertSame('', $response->body, 'a 304 must not carry a body');
        self::assertSame($etag, $response->headers['ETag']);
        self::assertSame('public, max-age=60', $response->headers['Cache-Control']);
        self::assertArrayNotHasKey('Content-Type', $response->headers);
    }

    public function testAWeakClientValidatorStillMatches(): void
    {
        $etag = $this->headers->etagFor('<html></html>');

        self::assertNotNull(
            $this->conditional->notModified(
                $this->request('GET', ['if-none-match' => 'W/' . $etag]),
                $etag,
                null
            ),
            'If-None-Match compares weakly, so W/"x" matches "x"'
        );
    }

    public function testAWildcardMatches(): void
    {
        self::assertNotNull(
            $this->conditional->notModified($this->request('GET', ['if-none-match' => '*']), '"abc"', null)
        );
    }

    public function testAListOfValidatorsMatchesAny(): void
    {
        self::assertNotNull(
            $this->conditional->notModified(
                $this->request('GET', ['if-none-match' => '"other", "abc", "third"']),
                '"abc"',
                null
            )
        );
    }

    public function testMismatchedEtagAndDateStillReturnsTheBody(): void
    {
        $response = $this->conditional->notModified(
            $this->request('GET', ['if-none-match' => '"stale"', 'if-modified-since' => 'Wed, 01 Jan 2031 00:00:00 GMT']),
            '"current"',
            1_700_000_000
        );

        self::assertNull(
            $response,
            'If-None-Match takes precedence: a date that would match must not override a stale ETag'
        );
    }

    public function testAnUnmodifiedDateAnswersNotModified(): void
    {
        $response = $this->conditional->notModified(
            $this->request('GET', ['if-modified-since' => 'Tue, 14 Nov 2023 22:13:20 GMT']),
            '"abc"',
            1_700_000_000
        );

        self::assertNotNull($response);
        self::assertSame(304, $response->status);
    }

    public function testAnOlderDateReturnsTheBody(): void
    {
        self::assertNull(
            $this->conditional->notModified(
                $this->request('GET', ['if-modified-since' => 'Mon, 13 Nov 2023 00:00:00 GMT']),
                '"abc"',
                1_700_000_000
            )
        );
    }

    public function testAnUnparseableDateIsIgnored(): void
    {
        self::assertNull(
            $this->conditional->notModified(
                $this->request('GET', ['if-modified-since' => 'not a date']),
                '"abc"',
                1_700_000_000
            )
        );
    }

    public function testAHeadRequestIsConditionalToo(): void
    {
        $etag = '"abc"';

        self::assertNotNull(
            $this->conditional->notModified($this->request('HEAD', ['if-none-match' => $etag]), $etag, null)
        );
    }

    public function testAPostWithAStaticValidatorIsNotConditional(): void
    {
        self::assertNull(
            $this->conditional->notModified($this->request('POST', ['if-none-match' => '*']), '"abc"', null),
            'only GET and HEAD ask for a 304'
        );
    }

    public function testNoValidatorsMeansTheBody(): void
    {
        self::assertNull($this->conditional->notModified($this->request(), '"abc"', 1_700_000_000));
    }
}
