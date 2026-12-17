<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * HTTP gate protecting browser installer routes with ownership proof and session lock (INS-002).
 */
final class BrowserSetupGuard implements Middleware
{
    public const SESSION_COOKIE_NAME = 'qa_setup_session';

    public function __construct(
        private readonly SetupOwnershipProof $ownership,
    ) {
    }

    /**
     * Handle POST submission of the one-time setup token and issue the HttpOnly owner session cookie.
     */
    public function handleTokenSubmission(Request $request): Response
    {
        $token = $this->extractSubmittedToken($request);

        try {
            $session = $this->ownership->verifyAndStartSession($token);
        } catch (SetupOwnershipDenied $e) {
            return $this->deny($e);
        }

        $cookie = sprintf(
            '%s=%s; Path=/; HttpOnly; SameSite=Strict%s',
            self::SESSION_COOKIE_NAME,
            $session->sessionId,
            $request->scheme === 'https' ? '; Secure' : '',
        );

        return new Response(
            status: 200,
            body: 'Ownership verified. Setup session started.',
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Set-Cookie' => $cookie,
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function process(Request $request, callable $next): Response
    {
        $cookieSession = $request->cookies[self::SESSION_COOKIE_NAME] ?? null;

        try {
            $session = $this->ownership->assertActiveSession($cookieSession);
        } catch (SetupOwnershipDenied $e) {
            return $this->deny($e);
        }

        return $next($request->withAttribute('setup_session', $session))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function extractSubmittedToken(Request $request): string
    {
        $headerToken = $request->header('x-setup-token');

        if ($headerToken !== null && trim($headerToken) !== '') {
            return trim($headerToken);
        }

        parse_str($request->body, $parsed);
        $formToken = $parsed['setup_token'] ?? null;

        return is_string($formToken) ? trim($formToken) : '';
    }

    private function deny(SetupOwnershipDenied $e): Response
    {
        return new Response(
            status: $e->httpStatus,
            body: $e->getMessage(),
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Setup-Deny-Reason' => $e->reason,
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
