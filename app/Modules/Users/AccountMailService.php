<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Auth\SessionStore;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\Mailer;

/**
 * The account emails a person actually receives: verification, password reset, address change and
 * security alerts.
 *
 * Three rules carry the security:
 *
 * 1. **A token is 256 bits from `random_bytes` and only its hash is stored.** A dump of the tokens
 *    table cannot be replayed into a password reset.
 * 2. **The reset request answers the same way whether or not the account exists.** A response that
 *    differs is an account-enumeration oracle, so an unknown address sends nothing and raises nothing.
 * 3. **A completed reset revokes every session for the user.** A reset is the moment a stolen session
 *    is most likely to be in use, and leaving the old ones alive defeats the reset.
 *
 * Templates are chosen by the recipient's stored locale, with a per-key fallback to English.
 */
final class AccountMailService
{
    public const PURPOSE_VERIFY = 'verify_email';

    public const PURPOSE_RESET = 'reset_password';

    public const PURPOSE_CHANGE = 'change_email';

    public const TOKEN_TTL_VERIFY = 86_400;

    public const TOKEN_TTL_RESET = 3_600;

    public const TOKEN_TTL_CHANGE = 3_600;

    public function __construct(
        private readonly Mailer $mailer,
        private readonly AccountTokenStore $tokens,
        private readonly SessionStore $sessions,
        private readonly AccountMailTemplates $templates,
        private readonly string $baseUrl,
    ) {
    }

    public function requestVerification(string $userId, string $email, string $name, string $locale): void
    {
        $link = $this->baseUrl . '/verify-email?token=' . $this->issue(self::PURPOSE_VERIFY, $userId, self::TOKEN_TTL_VERIFY);

        $this->send('verify_email', $email, $name, $locale, [
            'name' => $name,
            'link' => $link,
            'minutes' => (string) intdiv(self::TOKEN_TTL_VERIFY, 60),
        ]);
    }

    /**
     * Always returns without throwing, whether or not the address has an account.
     *
     * The caller renders one confirmation page for both cases; anything else is an enumeration
     * oracle, which is more valuable to an attacker than the reset itself.
     */
    public function requestPasswordReset(?string $userId, string $email, string $name, string $locale): void
    {
        if ($userId === null) {
            return;
        }

        $link = $this->baseUrl . '/reset-password?token=' . $this->issue(self::PURPOSE_RESET, $userId, self::TOKEN_TTL_RESET);

        $this->send('password_reset', $email, $name, $locale, [
            'name' => $name,
            'link' => $link,
            'minutes' => (string) intdiv(self::TOKEN_TTL_RESET, 60),
        ]);
    }

    /**
     * Spend a reset token. Returns false for unknown, expired and already-used tokens alike.
     */
    public function completePasswordReset(string $userId, string $token, string $email, string $name, string $locale): bool
    {
        $consumed = $this->tokens->consume(self::PURPOSE_RESET, hash('sha256', $token, true));

        if ($consumed === null || $consumed !== $userId) {
            return false;
        }

        // A reset means the account may be compromised: every session goes.
        $this->sessions->revokeForUser($userId);
        $this->tokens->invalidateFor($userId, self::PURPOSE_RESET);

        $this->sendSecurityAlert(
            $email,
            $name,
            $locale,
            'Your password was reset. Every other session has been signed out.'
        );

        return true;
    }

    public function requestEmailChange(string $userId, string $newEmail, string $name, string $locale): void
    {
        $link = $this->baseUrl . '/confirm-email?token=' . $this->issue(self::PURPOSE_CHANGE, $userId, self::TOKEN_TTL_CHANGE);

        $this->send('email_change', $newEmail, $name, $locale, [
            'name' => $name,
            'email' => $newEmail,
            'link' => $link,
            'minutes' => (string) intdiv(self::TOKEN_TTL_CHANGE, 60),
        ]);
    }

    public function sendSecurityAlert(string $email, string $name, string $locale, string $event): void
    {
        $this->send('security_alert', $email, $name, $locale, [
            'name' => $name,
            'event' => $event,
            'time' => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
    }

    /**
     * @param array<string, string> $variables
     */
    private function send(string $kind, string $to, string $name, string $locale, array $variables): void
    {
        $rendered = $this->templates->render($kind, $locale, $variables);

        $this->mailer->queue(new EmailMessage(
            to: $to,
            subject: $rendered['subject'],
            textBody: $rendered['text'],
            htmlBody: $rendered['html'],
            locale: $locale,
            priority: $kind === 'security_alert' ? EmailMessage::PRIORITY_HIGH : EmailMessage::PRIORITY_NORMAL,
            toName: $name,
        ));
    }

    /**
     * 256 bits from the CSPRNG, stored only as a SHA-256 digest.
     */
    private function issue(string $purpose, string $userId, int $ttlSeconds): string
    {
        $token = bin2hex(random_bytes(32));

        $this->tokens->issue($purpose, $userId, hash('sha256', $token, true), time() + $ttlSeconds);

        return $token;
    }
}
