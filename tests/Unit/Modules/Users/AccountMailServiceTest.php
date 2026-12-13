<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Users;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Users\AccountMailService;
use QuestionAnswer\Modules\Users\AccountMailTemplates;
use QuestionAnswer\Modules\Users\DatabaseAccountTokenStore;
use QuestionAnswer\Tests\Support\Auth\InMemorySessionStore;
use QuestionAnswer\Tests\Support\Mail\RecordingMailer;
use QuestionAnswer\Tests\Support\Users\InMemoryAccountTokenStore;

#[CoversClass(AccountMailTemplates::class)]
#[CoversClass(AccountMailService::class)]
#[CoversClass(DatabaseAccountTokenStore::class)]
final class AccountMailServiceTest extends TestCase
{
    private RecordingMailer $mailer;

    private InMemoryAccountTokenStore $tokens;

    private InMemorySessionStore $sessions;

    private AccountMailService $service;

    protected function setUp(): void
    {
        $this->mailer = new RecordingMailer();
        $this->tokens = new InMemoryAccountTokenStore();
        $this->sessions = new InMemorySessionStore();

        $this->service = new AccountMailService(
            $this->mailer,
            $this->tokens,
            $this->sessions,
            new AccountMailTemplates(dirname(__DIR__, 4) . '/resources/lang'),
            'https://example.com',
        );
    }


    private function tokenFrom(string $body): string
    {
        self::assertSame(1, preg_match('/token=([0-9a-f]{64})/', $body, $matches), 'the link must carry a 256-bit token');

        $token = $matches[1] ?? '';
        self::assertNotSame('', $token);

        return $token;
    }
    public function testVerificationQueuesOneMessageWithATokenLink(): void
    {
        $this->service->requestVerification('42', 'alice@example.com', 'Alice', 'en');

        self::assertCount(1, $this->mailer->queued);

        $message = $this->mailer->queued[0];

        self::assertSame('alice@example.com', $message->to);
        self::assertSame('Verify your email address', $message->subject);
        self::assertStringContainsString('https://example.com/verify-email?token=', $message->textBody);
        self::assertSame('en', $message->locale);
    }

    public function testTheTokenIsAtLeast256Bits(): void
    {
        $this->service->requestVerification('42', 'alice@example.com', 'Alice', 'en');

        $raw = $this->tokenFrom($this->mailer->queued[0]->textBody);

        self::assertSame(64, strlen($raw), '32 bytes is 256 bits');
        self::assertSame(32, strlen((string) hex2bin($raw)));
    }

    public function testTheStoredTokenIsAHashNotTheToken(): void
    {
        $this->service->requestVerification('42', 'alice@example.com', 'Alice', 'en');

        $raw = $this->tokenFrom($this->mailer->queued[0]->textBody);

        // The store keys on the digest: the raw token is not a key.
        self::assertNull($this->tokens->consume('verify_email', $raw));
        self::assertSame('42', $this->tokens->consume('verify_email', hash('sha256', $raw, true)));
    }

    public function testAResetForAnUnknownAddressSendsNothing(): void
    {
        $this->service->requestPasswordReset(null, 'nobody@example.com', 'Nobody', 'en');

        self::assertSame([], $this->mailer->queued);
        self::assertSame(0, $this->tokens->count(), 'no token is issued for an unknown address');
    }

    public function testAResetForAKnownAddressSendsTheLink(): void
    {
        $this->service->requestPasswordReset('42', 'alice@example.com', 'Alice', 'en');

        self::assertCount(1, $this->mailer->queued);
        self::assertStringContainsString('/reset-password?token=', $this->mailer->queued[0]->textBody);
    }

    public function testCompletingAResetRevokesSessionsAndAlerts(): void
    {
        $this->sessions->write('session-a', ['user_id' => '42', 'state' => 'authenticated'], time() + 3600, time() + 7200);
        $this->sessions->write('session-b', ['user_id' => '43', 'state' => 'authenticated'], time() + 3600, time() + 7200);

        $this->service->requestPasswordReset('42', 'alice@example.com', 'Alice', 'en');
        $raw = $this->tokenFrom($this->mailer->queued[0]->textBody);

        self::assertTrue($this->service->completePasswordReset('42', $raw, 'alice@example.com', 'Alice', 'en'));

        self::assertFalse($this->sessions->has('session-a'), 'the user\'s sessions are revoked');
        self::assertTrue($this->sessions->has('session-b'), 'another user\'s session is untouched');

        $alert = $this->mailer->queued[count($this->mailer->queued) - 1];

        self::assertSame('Security alert for your account', $alert->subject);
        self::assertStringContainsString('password was reset', $alert->textBody);
    }

    public function testAResetTokenCannotBeUsedTwice(): void
    {
        $this->service->requestPasswordReset('42', 'alice@example.com', 'Alice', 'en');
        $raw = $this->tokenFrom($this->mailer->queued[0]->textBody);

        self::assertTrue($this->service->completePasswordReset('42', $raw, 'alice@example.com', 'Alice', 'en'));
        self::assertFalse($this->service->completePasswordReset('42', $raw, 'alice@example.com', 'Alice', 'en'));
    }

    public function testAResetTokenIsBoundToItsUser(): void
    {
        $this->service->requestPasswordReset('42', 'alice@example.com', 'Alice', 'en');
        $raw = $this->tokenFrom($this->mailer->queued[0]->textBody);

        self::assertFalse($this->service->completePasswordReset('43', $raw, 'other@example.com', 'Other', 'en'));
    }

    public function testAnEmailChangeGoesToTheNewAddress(): void
    {
        $this->service->requestEmailChange('42', 'new@example.com', 'Alice', 'en');

        self::assertCount(1, $this->mailer->queued);
        self::assertSame('new@example.com', $this->mailer->queued[0]->to);
        self::assertStringContainsString('/confirm-email?token=', $this->mailer->queued[0]->textBody);
    }

    public function testAnAlertCarriesNoToken(): void
    {
        $this->service->sendSecurityAlert('alice@example.com', 'Alice', 'en', 'A recovery code was used.');

        self::assertCount(1, $this->mailer->queued);
        self::assertStringNotContainsString('token=', $this->mailer->queued[0]->textBody);
        self::assertSame('high', $this->mailer->queued[0]->priority);
    }

    public function testGermanRecipientsGetGermanTemplates(): void
    {
        $this->service->requestVerification('42', 'alice@example.com', 'Alice', 'de');

        self::assertSame('Bestätigen Sie Ihre E-Mail-Adresse', $this->mailer->queued[0]->subject);
        self::assertStringContainsString('Hallo Alice', $this->mailer->queued[0]->textBody);
    }

    public function testTheTemplateEscapesHtmlValues(): void
    {
        $templates = new AccountMailTemplates(dirname(__DIR__, 4) . '/resources/lang');

        $rendered = $templates->render('verify_email', 'en', [
            'name' => '<script>alert(1)</script>',
            'link' => 'https://example.com/verify?token=abc',
            'minutes' => '60',
        ]);

        self::assertStringNotContainsString('<script>', $rendered['html']);
        self::assertStringContainsString('&lt;script&gt;', $rendered['html']);
        self::assertStringContainsString('<script>', $rendered['text'], 'plain text is not escaped');
    }

    public function testAnUnknownLocaleFallsBackToEnglish(): void
    {
        $templates = new AccountMailTemplates(dirname(__DIR__, 4) . '/resources/lang');

        $rendered = $templates->render('verify_email', 'zz', [
            'name' => 'Alice',
            'link' => 'https://example.com/verify?token=abc',
            'minutes' => '60',
        ]);

        self::assertSame('Verify your email address', $rendered['subject']);
    }

    public function testALocaleCannotTraverseTheCatalogue(): void
    {
        $templates = new AccountMailTemplates(dirname(__DIR__, 4) . '/resources/lang');

        $rendered = $templates->render('verify_email', '../../etc', [
            'name' => 'Alice',
            'link' => 'x',
            'minutes' => '1',
        ]);

        self::assertSame('Verify your email address', $rendered['subject']);
    }

    public function testAnUnknownTemplateKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new AccountMailTemplates(dirname(__DIR__, 4) . '/resources/lang'))->render('invoice', 'en', []);
    }
}
