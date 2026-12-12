<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Adds the hardening headers to every response and makes the CSP nonce available to the renderer.
 *
 * The nonce is created **before** the next stage runs and attached to the request, so a template that
 * emits an inline script can read it; adding it afterwards would produce a policy that no rendered
 * page could satisfy.
 *
 * A header the application already set is left alone: the page cache, for instance, sets its own
 * `Cache-Control`, and a middleware that overwrote it would silently break caching.
 */
final class SecurityHeadersMiddleware implements Middleware
{
    public function __construct(
        private readonly SecurityHeaders $headers = new SecurityHeaders(),
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $nonce = $this->headers->nonce();

        /** @var Response $response */
        $response = $next($request->withAttribute(SecurityHeaders::CSP_ATTRIBUTE, $nonce));

        $existing = $response->headers;

        foreach ($this->headers->headers($nonce, $request->scheme === 'https') as $name => $value) {
            if (!array_key_exists($name, $existing)) {
                $existing[$name] = $value;
            }
        }

        return new Response($response->status, $response->body, $existing);
    }
}
