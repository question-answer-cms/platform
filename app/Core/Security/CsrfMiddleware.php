<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Security\CsrfTokenManager;

/**
 * Refuses state-changing requests that a browser did not originate from this site.
 *
 * A cookie is an **ambient credential**: the browser attaches it to a request another site caused,
 * so the server cannot tell the two apart by the cookie alone. Two independent signals close that:
 *
 * 1. **A synchronizer token** the cross-site page cannot read, minted per session and purpose.
 * 2. **The request's own origin**, from `Origin` when present and `Sec-Fetch-Site` otherwise. If
 *    neither is present the request is refused: missing evidence is not "probably fine".
 *
 * A Bearer request that also carries the session cookie is refused outright. Which credential the
 * request meant to use is ambiguous, and an API call that happens to ride a browser session is
 * exactly how a CSRF check gets skipped by accident.
 *
 * Bearer requests *without* a cookie pass without a token, because there is no ambient credential for
 * a cross-site page to borrow.
 */
final class CsrfMiddleware implements Middleware
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    private const FORM_CONTENT_TYPE = 'application/x-www-form-urlencoded';

    public function __construct(
        private readonly CsrfTokenManager $tokens,
        private readonly string $sessionCookieName = SessionCookie::NAME,
        private readonly string $purpose = 'default',
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $sessionId = $request->cookies[$this->sessionCookieName] ?? null;
        $hasSession = is_string($sessionId) && $sessionId !== '';
        $usesBearer = str_starts_with(strtolower((string) $request->header('authorization', '')), 'bearer ');

        if ($usesBearer && $hasSession) {
            return $this->refuse('A request must not use a token and a session cookie together.');
        }

        if (in_array(strtoupper($request->method), self::SAFE_METHODS, true)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        if ($usesBearer) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        if (!$hasSession) {
            // Anonymous forms need a short-lived pre-session so there is a session to bind a token
            // to; without one there is nothing to verify against, and accepting the request would
            // make the check optional.
            return $this->refuse('The form session has expired. Reload the page and try again.');
        }

        if (!$this->isSameOrigin($request)) {
            return $this->refuse('The request did not originate from this site.');
        }

        $submitted = $this->submittedToken($request);

        if ($submitted === null || !$this->tokens->verify($sessionId, $submitted, $this->purpose)) {
            return $this->refuse('The form has expired or was already used. Reload the page and try again.');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }

    private function submittedToken(Request $request): ?string
    {
        $header = $request->header('x-csrf-token');

        if (is_string($header) && $header !== '') {
            return $header;
        }

        $contentType = strtolower((string) $request->header('content-type', ''));

        if (str_starts_with($contentType, self::FORM_CONTENT_TYPE) && $request->body !== '') {
            parse_str($request->body, $fields);

            return isset($fields['_token']) && is_string($fields['_token']) ? $fields['_token'] : null;
        }

        return null;
    }

    private function isSameOrigin(Request $request): bool
    {
        $origin = $request->header('origin');

        if (is_string($origin) && $origin !== '') {
            $parts = parse_url($origin);

            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return false;
            }

            $port = isset($parts['port']) ? ':' . $parts['port'] : '';

            return strtolower($parts['scheme']) === strtolower($request->scheme)
                && strtolower((string) $parts['host']) === strtolower($request->host)
                && ($port === '' || $port === $this->defaultPortSuffix($request->scheme));
        }

        // Sec-Fetch-Site is set by the browser and cannot be set by script; "none" is a direct
        // navigation from the address bar or a bookmark.
        $fetchSite = $request->header('sec-fetch-site');

        return is_string($fetchSite) && in_array(strtolower($fetchSite), ['same-origin', 'none'], true);
    }

    private function defaultPortSuffix(string $scheme): string
    {
        return strtolower($scheme) === 'https' ? ':443' : ':80';
    }

    private function refuse(string $message): Response
    {
        return new Response(403, $message, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
