<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Decides what the public page cache may store and serve.
 *
 * This is the most dangerous class in the cache: a mistake here serves one visitor's page to
 * another. The rules therefore fail closed — every condition must be explicitly met, and the
 * absence of a signal (no `Cache-Control: public`, an unreadable header) means "do not store".
 *
 * Refused, always:
 *
 * - anything but a GET being stored (a HEAD may be *served* from a GET entry);
 * - any status but 200;
 * - a request carrying a session cookie, an `Authorization` header or another token;
 * - a request whose actor is pending MFA — that session sees a reduced page;
 * - a response carrying `Set-Cookie`;
 * - a response whose `Cache-Control` is missing, `private` or `no-store`;
 * - a response whose `Vary` names `Cookie`, since the key does not vary by cookie.
 *
 * `reason()` exists so a caller can log why a page was not cached, and so tests can assert the
 * specific rule that fired rather than merely "not cached".
 */
final class PageCachePolicy
{
    public function __construct(
        private readonly string $sessionCookieName = 'qa_session',
    ) {
    }

    /**
     * Null when the response may be stored; otherwise the rule that refused it.
     */
    public function reason(Request $request, Response $response, bool $pendingMfa = false): ?string
    {
        if (strtoupper($request->method) !== 'GET') {
            return 'method';
        }

        if ($response->status !== 200) {
            return 'status';
        }

        if ($pendingMfa) {
            return 'pending-mfa';
        }

        if ($this->hasSession($request)) {
            return 'session';
        }

        if ($this->hasToken($request)) {
            return 'token';
        }

        if ($this->header($response, 'set-cookie') !== null) {
            return 'set-cookie';
        }

        $cacheControl = strtolower($this->header($response, 'cache-control') ?? '');

        if ($cacheControl === '' || !str_contains($cacheControl, 'public')) {
            return 'not-public';
        }

        if (str_contains($cacheControl, 'no-store') || str_contains($cacheControl, 'private')) {
            return 'not-public';
        }

        $vary = strtolower($this->header($response, 'vary') ?? '');

        if (str_contains($vary, 'cookie')) {
            return 'vary-cookie';
        }

        return null;
    }

    public function isStorable(Request $request, Response $response, bool $pendingMfa = false): bool
    {
        return $this->reason($request, $response, $pendingMfa) === null;
    }

    /**
     * Whether a request may be answered from the cache.
     *
     * HEAD is served like GET (with the body dropped), because a HEAD hit that misses would boot
     * the kernel for nothing.
     */
    public function mayServe(Request $request, bool $pendingMfa = false): ?string
    {
        $method = strtoupper($request->method);

        if ($method !== 'GET' && $method !== 'HEAD') {
            return 'method';
        }

        if ($pendingMfa) {
            return 'pending-mfa';
        }

        if ($this->hasSession($request)) {
            return 'session';
        }

        if ($this->hasToken($request)) {
            return 'token';
        }

        return null;
    }

    public function hasSession(Request $request): bool
    {
        if (array_key_exists($this->sessionCookieName, $request->cookies)) {
            return true;
        }

        $cookie = $this->header($request, 'cookie');

        return $cookie !== null && str_contains($cookie, $this->sessionCookieName . '=');
    }

    private function hasToken(Request $request): bool
    {
        return $this->header($request, 'authorization') !== null
            || $this->header($request, 'x-api-key') !== null;
    }

    private function header(Request|Response $message, string $name): ?string
    {
        foreach ($message->headers as $key => $value) {
            if (strtolower($key) === $name) {
                return is_string($value) ? $value : null;
            }
        }

        return null;
    }
}
