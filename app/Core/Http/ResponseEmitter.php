<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Turns a Response into bytes on the wire, refusing anything that could split it.
 *
 * `Response` already rejects CR, LF and NUL when it is constructed, so the check here
 * is deliberate duplication: emission is the point of no return, and a second refusal
 * costs one regex while a missed one costs response splitting. It is also the only
 * place a header is validated if one ever reaches emission by another route.
 *
 * `prepare()` is where the behaviour lives and is unit tested; `send()` is three SAPI
 * calls and is the one part this task cannot assert in a CLI test.
 */
final class ResponseEmitter
{
    /**
     * @throws InvalidArgumentException When a header name or value contains CR, LF or NUL.
     */
    public function prepare(Response $response, bool $headRequest = false): EmittedResponse
    {
        $headers = [];
        $seen = [];

        foreach ($response->headers as $name => $values) {
            $lower = strtolower($name);
            // PHP's header() replaces by default, so a repeated header such as
            // Set-Cookie would silently overwrite the earlier value. The first
            // occurrence replaces; every later one appends.
            $replace = !isset($seen[$lower]);
            $seen[$lower] = true;

            foreach (is_array($values) ? $values : [$values] as $index => $value) {
                self::assertSafeHeader($name, $value);
                $headers[] = [
                    'name' => $name,
                    'value' => $value,
                    'replace' => $replace && $index === 0,
                ];
            }
        }

        return new EmittedResponse(
            status: $response->status,
            headers: $headers,
            // A HEAD response carries the headers of the GET it mirrors and no body.
            body: $headRequest ? '' : $response->body,
        );
    }

    /**
     * @throws InvalidArgumentException When the header contains CR, LF or NUL.
     */
    public static function assertSafeHeader(string $name, string $value): void
    {
        if (preg_match('/[\r\n\x00]/', $name . $value) === 1) {
            throw new InvalidArgumentException('Refusing to emit a header containing CR, LF or NUL.');
        }
    }

    public function send(EmittedResponse $emitted): void
    {
        if (!headers_sent()) {
            http_response_code($emitted->status);

            foreach ($emitted->headers as $header) {
                header($header['name'] . ': ' . $header['value'], $header['replace']);
            }
        }

        if ($emitted->body !== '') {
            echo $emitted->body;
        }
    }
}
