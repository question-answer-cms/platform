<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Modules\Installer\BrowserSetupGuard;
use QuestionAnswer\Modules\Installer\SetupOwnershipDenied;
use QuestionAnswer\Modules\Installer\SetupOwnershipProof;

/**
 * Verifies INS-002: one-time setup token written to storage/, short expiry,
 * single-use invalidation, hashed state persistence, and exclusive session lock
 * rejecting missing, wrong, expired, reused tokens and a second visitor racing the owner.
 */
final class BrowserSetupAndOwnershipProofTest extends TestCase
{
    private string $storageDir = '';
    private int $now = 1797600000;

    protected function setUp(): void
    {
        $this->now = 1797600000;
        $this->storageDir = sys_get_temp_dir() . '/qa-ins-002-' . bin2hex(random_bytes(8));
        mkdir($this->storageDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storageDir)) {
            $entries = scandir($this->storageDir);

            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $path = $this->storageDir . '/' . $entry;

                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }

            rmdir($this->storageDir);
        }
    }

    private function createProof(): SetupOwnershipProof
    {
        return new SetupOwnershipProof($this->storageDir, fn (): int => $this->now);
    }

    private function readIssuedToken(string $tokenFilePath): string
    {
        self::assertFileExists($tokenFilePath);
        $raw = file_get_contents($tokenFilePath);
        self::assertIsString($raw);

        return trim($raw);
    }

    public function testOwnerProvesFileControlStartsSessionAndStateStoresOnlyHashes(): void
    {
        $proof = $this->createProof();
        $challenge = $proof->issueToken(600);
        $plainToken = $this->readIssuedToken($challenge->tokenFilePath);

        $guard = new BrowserSetupGuard($proof);
        $submitResp = $guard->handleTokenSubmission(new Request(
            method: 'POST',
            path: '/install/verify',
            body: 'setup_token=' . rawurlencode($plainToken),
        ));

        self::assertSame(200, $submitResp->status);
        self::assertFileDoesNotExist($challenge->tokenFilePath);
        self::assertSame('no-store, private', $submitResp->headers['Cache-Control'] ?? null);

        $setCookie = $submitResp->headers['Set-Cookie'] ?? '';
        self::assertIsString($setCookie);
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringContainsString('SameSite=Strict', $setCookie);
        if (preg_match('/qa_setup_session=([^;]+)/', $setCookie, $matches) !== 1) {
            self::fail('Expected qa_setup_session cookie in Set-Cookie header.');
        }

        $sessionId = $matches[1];

        // Persisted state must never contain plaintext token or plaintext session ID.
        $stateRaw = file_get_contents($proof->stateFilePath());
        self::assertIsString($stateRaw);
        self::assertStringNotContainsString($plainToken, $stateRaw);
        self::assertStringNotContainsString($sessionId, $stateRaw);

        // Owner's session cookie passes the installer route guard.
        $next = static fn (Request $req): Response => new Response(200, 'step-ok');
        $allowed = $guard->process(
            new Request('GET', '/install/database', cookies: [BrowserSetupGuard::SESSION_COOKIE_NAME => $sessionId]),
            $next,
        );
        self::assertSame(200, $allowed->status);
        self::assertSame('step-ok', $allowed->body);
    }

    public function testMissingAndWrongTokensAreRefusedWithoutConsumingValidToken(): void
    {
        $proof = $this->createProof();
        $challenge = $proof->issueToken(600);
        $validToken = $this->readIssuedToken($challenge->tokenFilePath);
        $guard = new BrowserSetupGuard($proof);

        $missing = $guard->handleTokenSubmission(new Request('POST', '/install/verify', body: ''));
        self::assertSame(403, $missing->status);
        self::assertSame(SetupOwnershipDenied::REASON_MISSING_TOKEN, $missing->headers['X-Setup-Deny-Reason'] ?? null);

        $wrong = $guard->handleTokenSubmission(new Request('POST', '/install/verify', body: 'setup_token=wrong-value'));
        self::assertSame(403, $wrong->status);
        self::assertSame(SetupOwnershipDenied::REASON_WRONG_TOKEN, $wrong->headers['X-Setup-Deny-Reason'] ?? null);

        // Valid token is still usable after failed guesses.
        $ok = $guard->handleTokenSubmission(new Request('POST', '/install/verify', body: 'setup_token=' . $validToken));
        self::assertSame(200, $ok->status);
    }

    public function testExpiredTokenIsRefusedAndRemoved(): void
    {
        $proof = $this->createProof();
        $challenge = $proof->issueToken(300);
        $token = $this->readIssuedToken($challenge->tokenFilePath);

        // Advance clock past token expiry.
        $this->now += 301;

        $guard = new BrowserSetupGuard($proof);
        $resp = $guard->handleTokenSubmission(new Request('POST', '/install/verify', body: 'setup_token=' . $token));
        self::assertSame(403, $resp->status);
        self::assertSame(SetupOwnershipDenied::REASON_EXPIRED_TOKEN, $resp->headers['X-Setup-Deny-Reason'] ?? null);
        self::assertFileDoesNotExist($challenge->tokenFilePath);
    }

    public function testReusedTokenIsRefusedEvenAfterSessionExpires(): void
    {
        $proof = $this->createProof();
        $challenge = $proof->issueToken(600);
        $token = $this->readIssuedToken($challenge->tokenFilePath);

        $proof->verifyAndStartSession($token, sessionTtlSeconds: 60);

        // Expire the active session so the session lock no longer shadows the reuse check.
        $this->now += 61;

        try {
            $proof->verifyAndStartSession($token);
            self::fail('Reusing a consumed setup token must be denied.');
        } catch (SetupOwnershipDenied $e) {
            self::assertSame(403, $e->httpStatus);
            self::assertSame(SetupOwnershipDenied::REASON_REUSED_TOKEN, $e->reason);
        }
    }

    public function testSecondVisitorRacingOwnerIsLockedOut(): void
    {
        $proof = $this->createProof();
        $challenge = $proof->issueToken(600);
        $token = $this->readIssuedToken($challenge->tokenFilePath);
        $guard = new BrowserSetupGuard($proof);

        // Owner claims the setup session first.
        $ownerSession = $proof->verifyAndStartSession($token, sessionTtlSeconds: 1800);

        // Second visitor racing with the same token is locked out with 423.
        $racerSubmit = $guard->handleTokenSubmission(
            new Request('POST', '/install/verify', body: 'setup_token=' . $token),
        );
        self::assertSame(423, $racerSubmit->status);
        self::assertSame(SetupOwnershipDenied::REASON_SESSION_LOCKED, $racerSubmit->headers['X-Setup-Deny-Reason'] ?? null);

        // Second visitor trying to access an installer step with no cookie or forged cookie is locked out with 423.
        $next = static fn (Request $req): Response => new Response(200, 'should-not-run');
        $racerNoCookie = $guard->process(new Request('GET', '/install/database'), $next);
        self::assertSame(423, $racerNoCookie->status);

        $racerWrongCookie = $guard->process(
            new Request('GET', '/install/database', cookies: [BrowserSetupGuard::SESSION_COOKIE_NAME => 'forged-session']),
            $next,
        );
        self::assertSame(423, $racerWrongCookie->status);

        // Second visitor cannot force re-issuance of a new token while owner session is active.
        try {
            $proof->issueToken(600);
            self::fail('Issuing a new setup token while an active session exists must be refused.');
        } catch (SetupOwnershipDenied $e) {
            self::assertSame(423, $e->httpStatus);
            self::assertSame(SetupOwnershipDenied::REASON_SESSION_LOCKED, $e->reason);
        }

        // Original owner session remains valid throughout.
        $ownerResp = $guard->process(
            new Request('GET', '/install/database', cookies: [BrowserSetupGuard::SESSION_COOKIE_NAME => $ownerSession->sessionId]),
            $next,
        );
        self::assertSame(200, $ownerResp->status);
    }
}
