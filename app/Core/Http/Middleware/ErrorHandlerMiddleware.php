<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http\Middleware;

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Contracts\Logging\Redactor;
use Throwable;

/**
 * Turns any uncaught Throwable into a generic response, and logs the detail.
 *
 * The asymmetry is the whole design: the **response** tells the visitor nothing beyond
 * "something went wrong, here is a reference", while the **log** carries what an operator
 * needs. A stack trace, an absolute path or a database error in the page is how an attacker
 * learns the framework version, the deployment layout and sometimes a credential — and the
 * person reading the page never needs any of it.
 *
 * Two response shapes, per RFC 9457 for machine clients:
 *
 * - HTML for a browser, with the request ID so a support request can be correlated.
 * - `application/problem+json` when the client asked for JSON or the path is under `/api/`.
 *
 * The failure is logged through the `Logger` contract with the request ID, method, path and
 * exception class, and the message passes through `Redactor` first. Logging is wrapped so a
 * broken logger cannot turn a handled error into an unhandled one.
 */
final class ErrorHandlerMiddleware implements Middleware
{
    private const TITLE = 'Internal Server Error';

    public function __construct(
        private readonly Logger $logger,
        private readonly Redactor $redactor,
        private readonly bool $debug = false,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        try {
            return $next($request);
        } catch (Throwable $exception) {
            $requestId = $this->requestId($request);

            $this->log($exception, $request, $requestId);

            return $this->wantsJson($request)
                ? $this->problemDocument($request, $requestId, $exception)
                : $this->htmlPage($requestId);
        }
    }

    /**
     * Prefer the id assigned by the request-timing stage; fall back to a random one so a
     * response always has a reference, even before that middleware runs.
     */
    private function requestId(Request $request): string
    {
        $assigned = $request->attribute('requestId');

        return is_string($assigned) && $assigned !== '' ? $assigned : bin2hex(random_bytes(8));
    }

    private function wantsJson(Request $request): bool
    {
        $accept = $request->header('Accept') ?? '';

        if (str_contains($accept, 'application/json') || str_contains($accept, 'application/problem+json')) {
            return true;
        }

        return str_starts_with($request->path, '/api/') || $request->path === '/api';
    }

    private function htmlPage(string $requestId): Response
    {
        $reference = htmlspecialchars($requestId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $body = '<!doctype html>' . "\n"
            . '<html lang="en">' . "\n"
            . '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>Something went wrong</title>'
            . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;line-height:1.5;'
            . 'max-width:40rem;margin:10vh auto;padding:0 1.5rem;color:#1a1f23;background:#fff}'
            . 'h1{font-size:1.5rem;margin:0 0 .5rem}code{background:#f7f8f8;padding:.1em .35em;border-radius:4px}'
            . '@media (prefers-color-scheme:dark){body{color:#e8ebec;background:#12171a}code{background:#1a2024}}'
            . '</style></head>' . "\n"
            . '<body>' . "\n"
            . '<h1>Something went wrong</h1>' . "\n"
            . '<p>The error has been logged. If you contact support, quote this reference:</p>' . "\n"
            . '<p><code>' . $reference . '</code></p>' . "\n"
            . '</body>' . "\n"
            . '</html>' . "\n";

        return new Response(500, $body, $this->headers('text/html; charset=utf-8', $requestId));
    }

    private function problemDocument(Request $request, string $requestId, Throwable $exception): Response
    {
        $problem = [
            'type' => 'about:blank',
            'title' => self::TITLE,
            'status' => 500,
            'detail' => $this->debug
                ? $this->redactor->redactString($exception->getMessage())
                : 'An unexpected error occurred.',
            'instance' => $request->path,
            'requestId' => $requestId,
        ];

        try {
            $body = json_encode($problem, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            $body = '{"type":"about:blank","title":"Internal Server Error","status":500}';
        }

        return new Response(500, $body, $this->headers('application/problem+json; charset=utf-8', $requestId));
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $contentType, string $requestId): array
    {
        return [
            'Content-Type' => $contentType,
            // A 500 must never be cached and served to the next visitor.
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-Id' => $requestId,
        ];
    }

    private function log(Throwable $exception, Request $request, string $requestId): void
    {
        try {
            $this->logger->error('Unhandled exception while handling a request', [
                'requestId' => $requestId,
                'method' => $request->method,
                'path' => $request->path,
                'exception' => $exception::class,
                'message' => $this->redactor->redactString($exception->getMessage()),
            ]);
        } catch (Throwable) {
            // A broken logger must not turn a handled error into an unhandled one.
        }
    }
}
