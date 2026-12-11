<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The `__Host-` session cookie.
 *
 * `__Host-` is the strictest cookie prefix browsers enforce: the cookie must be `Secure`, must have
 * `Path=/`, and must not set `Domain`. Those three constraints together mean only the host that set
 * it can read it — a subdomain cannot overwrite it, and a network attacker cannot inject one over
 * plain HTTP. `Secure` and `HttpOnly` are set explicitly as well, so the intent survives a framework
 * or proxy that rewrites attributes.
 *
 * `SameSite=Lax` rather than `Strict`: `Strict` would drop the cookie on a normal top-level
 * navigation from an external link, which signs a user out every time they arrive from a search
 * result, and the state-changing surfaces are already protected with CSRF tokens.
 *
 * Extracted values are validated as 32 hex characters, so a cookie value cannot smuggle a session ID
 * of a different shape into the store lookup.
 */
final class SessionCookie
{
    public const NAME = '__Host-qa_session';

    public const PATTERN = '/^[0-9a-f]{32}$/';

    /**
     * @param string $sessionId The opaque ID from SessionManager.
     */
    public function header(string $sessionId, int $maxAgeSeconds): string
    {
        return sprintf(
            '%s=%s; Path=/; Max-Age=%d; Secure; HttpOnly; SameSite=Lax',
            self::NAME,
            $sessionId,
            max(0, $maxAgeSeconds)
        );
    }

    public function clear(): string
    {
        return self::NAME . '=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Lax';
    }

    /**
     * Pull the session ID out of a raw `Cookie` header, or null when absent or malformed.
     */
    public function extract(?string $cookieHeader): ?string
    {
        if ($cookieHeader === null || $cookieHeader === '') {
            return null;
        }

        foreach (explode(';', $cookieHeader) as $pair) {
            $parts = explode('=', trim($pair), 2);

            if (count($parts) !== 2 || $parts[0] !== self::NAME) {
                continue;
            }

            $value = trim($parts[1]);

            return preg_match(self::PATTERN, $value) === 1 ? $value : null;
        }

        return null;
    }
}
