<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The response hardening headers, in one place.
 *
 * The content security policy is **nonce-based**: `script-src 'self' 'nonce-…'` means an injected
 * `<script>` without the current nonce does not run, while the application's own inline bootstrap
 * can. A static `'unsafe-inline'` would be simpler and would defeat the purpose.
 *
 * `HSTS` is only sent over HTTPS: sending it over plain HTTP is ignored by browsers and alerting on
 * it teaches operators to ignore alerts.
 *
 * `frame-ancestors 'none'` and `X-Frame-Options: DENY` are both sent — the second for browsers that
 * predate the first — because clickjacking protection is worth the duplication.
 */
final class SecurityHeaders
{
    public const CSP_ATTRIBUTE = 'csp_nonce';

    public function nonce(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, string>
     */
    public function headers(string $nonce, bool $https): array
    {
        $headers = [
            'Content-Security-Policy' => $this->policy($nonce),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];

        if ($https) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        return $headers;
    }

    private function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "base-uri 'none'",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
            "script-src 'self' 'nonce-" . $nonce . "'",
            "style-src 'self' 'nonce-" . $nonce . "'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
        ]);
    }
}
