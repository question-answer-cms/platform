<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\InMemoryRateLimiter;
use QuestionAnswer\Core\Security\MfaService;
use QuestionAnswer\Core\Security\PendingMfaLogin;
use QuestionAnswer\Core\Security\SessionManager;
use QuestionAnswer\Core\Security\Totp;
use QuestionAnswer\Tests\Support\Auth\InMemorySessionStore;
use QuestionAnswer\Tests\Support\Security\FakeSecretBox;
use QuestionAnswer\Tests\Support\Security\InMemoryMfaCredentialStore;
use QuestionAnswer\Tests\Support\Security\TotpCode;

#[CoversClass(PendingMfaLogin::class)]
final class PendingMfaLoginTest extends TestCase
{
    private int $now = 0;

    private InMemorySessionStore $sessionStore;

    private SessionManager $sessions;

    private MfaService $mfa;

    private PendingMfaLogin $login;

    private string $secret = '';

    protected function setUp(): void
    {
        $this->now = time();
        $this->sessionStore = new InMemorySessionStore();
        $this->sessions = new SessionManager($this->sessionStore, 1800, 43200, fn (): int => $this->now);
        $this->mfa = new MfaService(new Totp(), new InMemoryMfaCredentialStore(), new FakeSecretBox());
        $this->limiter = new InMemoryRateLimiter(fn (): int => $this->now);
        $this->login = new PendingMfaLogin($this->sessions, $this->mfa, $this->limiter);
    }

    private InMemoryRateLimiter $limiter;

    private function enrol(string $userId = '42'): void
    {
        $enrolment = $this->mfa->beginEnrolment($userId, $userId . '@example.com');

        $this->mfa->confirmEnrolment($userId, TotpCode::at($enrolment['secret'], $this->now));

        $this->secret = $enrolment['secret'];
    }

    private function pendingSession(string $userId = '42'): string
    {
        return $this->sessions->create($userId, SessionManager::STATE_PENDING_MFA)['session_id'];
    }

    private function currentCode(): string
    {
        // The confirmation advanced the replay floor to the current step, so the next step is the
        // first one that can be accepted.
        return TotpCode::at($this->secret, $this->now + 30);
    }

    public function testAPendingSessionIsElevatedByAValidCode(): void
    {
        $this->enrol();
        $sessionId = $this->pendingSession();

        self::assertTrue($this->login->attempt($sessionId, $this->currentCode()));
        self::assertFalse($this->sessionStore->has($sessionId), 'elevation rotates the session id');
    }

    public function testAMissingSessionIsRefused(): void
    {
        self::assertFalse($this->login->attempt('does-not-exist', '123456'));
    }

    public function testAnAuthenticatedSessionCannotBeElevatedAgain(): void
    {
        $this->enrol();
        $sessionId = $this->sessions->create('42', SessionManager::STATE_AUTHENTICATED)['session_id'];

        // A caller trying to re-enter the flow must not be helped: this is a bypass attempt.
        self::assertFalse($this->login->attempt($sessionId, $this->currentCode()));
    }

    public function testAWrongCodeDoesNotElevate(): void
    {
        $this->enrol();
        $sessionId = $this->pendingSession();

        self::assertFalse($this->login->attempt($sessionId, '000000'));
        self::assertTrue($this->sessionStore->has($sessionId), 'one failure does not end the session');
        self::assertFalse($this->sessions->isAuthenticated($this->sessions->load($sessionId) ?? []));
    }

    public function testRepeatedFailuresEndThePendingSession(): void
    {
        $this->enrol();
        $sessionId = $this->pendingSession();

        for ($i = 0; $i < 5; $i++) {
            $this->login->attempt($sessionId, '000000');
        }

        // The next attempt is refused by the limiter even with the right code, and the session is
        // destroyed, so guessing has to start again with the password.
        self::assertFalse($this->login->attempt($sessionId, $this->currentCode()));
        self::assertFalse($this->sessionStore->has($sessionId));
    }

    public function testARecoveryCodeCompletesTheLogin(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', '42@example.com');
        $codes = $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], $this->now));
        $sessionId = $this->pendingSession();

        self::assertTrue($this->login->attempt($sessionId, $codes[0]));
    }

    public function testASpentRecoveryCodeCannotBeReused(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', '42@example.com');
        $codes = $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], $this->now));

        self::assertTrue($this->login->attempt($this->pendingSession(), $codes[0]));
        self::assertFalse($this->login->attempt($this->pendingSession(), $codes[0]));
    }
}
