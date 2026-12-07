<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Http\EmittedResponse;
use QuestionAnswer\Core\Http\ResponseEmitter;

#[CoversClass(ResponseEmitter::class)]
#[CoversClass(EmittedResponse::class)]
final class ResponseEmitterTest extends TestCase
{
    private function emitter(): ResponseEmitter
    {
        return new ResponseEmitter();
    }

    public function testFlattensHeadersInOrderAndKeepsRepeatedValues(): void
    {
        $response = new Response(
            status: 201,
            body: 'created',
            headers: [
                'Content-Type' => 'text/html; charset=utf-8',
                'Set-Cookie' => ['a=1; Path=/', 'b=2; Path=/'],
            ]
        );

        $emitted = $this->emitter()->prepare($response);

        self::assertSame(201, $emitted->status);
        self::assertSame('created', $emitted->body);
        self::assertSame(
            [
                ['name' => 'Content-Type', 'value' => 'text/html; charset=utf-8', 'replace' => true],
                ['name' => 'Set-Cookie', 'value' => 'a=1; Path=/', 'replace' => true],
                ['name' => 'Set-Cookie', 'value' => 'b=2; Path=/', 'replace' => false],
            ],
            $emitted->headers
        );
    }

    public function testARepeatedHeaderAppendsInsteadOfReplacing(): void
    {
        // PHP's header() replaces by default; without this flag the second Set-Cookie
        // would silently drop the first, logging the user out of whichever cookie lost.
        $emitted = $this->emitter()->prepare(new Response(200, '', [
            'Set-Cookie' => ['a=1', 'b=2', 'c=3'],
        ]));

        self::assertSame([true, false, false], array_column($emitted->headers, 'replace'));
    }

    public function testAHeadRequestKeepsHeadersAndDropsTheBody(): void
    {
        $response = new Response(200, str_repeat('x', 1024), ['Content-Type' => 'text/plain']);

        $emitted = $this->emitter()->prepare($response, headRequest: true);

        self::assertSame('', $emitted->body, 'a HEAD response must not carry a body');
        self::assertCount(1, $emitted->headers, 'but it carries the headers of the GET it mirrors');
    }

    public function testAGetRequestKeepsTheBody(): void
    {
        $emitted = $this->emitter()->prepare(new Response(200, 'payload'));

        self::assertSame('payload', $emitted->body);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function splittingHeaders(): iterable
    {
        yield 'CRLF in a value' => ['X-Thing', "value\r\nSet-Cookie: admin=1"];
        yield 'bare LF in a value' => ['X-Thing', "value\nSet-Cookie: admin=1"];
        yield 'bare CR in a value' => ['X-Thing', "value\rX-Thing: 1"];
        yield 'CRLF in a name' => ["X-Thing\r\nSet-Cookie", 'value'];
        yield 'NUL in a value' => ['X-Thing', "value\x00"];
    }

    #[DataProvider('splittingHeaders')]
    public function testEmissionRefusesAHeaderThatCouldSplitTheResponse(string $name, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        ResponseEmitter::assertSafeHeader($name, $value);
    }

    public function testAnOrdinaryHeaderPassesTheCheck(): void
    {
        self::expectNotToPerformAssertions();

        ResponseEmitter::assertSafeHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function testTheContractRejectsAControlByteBeforeItEverReachesEmission(): void
    {
        // The defence in depth is only meaningful if the first line holds: Response throws.
        $this->expectException(InvalidArgumentException::class);

        new Response(200, '', ['X-Thing' => "a\r\nb"]);
    }

    public function testANonStandardStatusStillCarriesItsHeaders(): void
    {
        $emitted = $this->emitter()->prepare(new Response(418, 'teapot', ['X-Reason' => 'RFC 2324']));

        self::assertSame(418, $emitted->status);
        self::assertSame([['name' => 'X-Reason', 'value' => 'RFC 2324', 'replace' => true]], $emitted->headers);
    }
}
