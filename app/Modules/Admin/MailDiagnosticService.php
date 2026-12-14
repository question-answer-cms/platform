<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\Mailer;
use RuntimeException;

/**
 * The Admin "send test email" diagnostic.
 *
 * It is gated by **step-up verification** and an explicit ability, because a test email is an outbound
 * message an administrator can send to any address: without the step-up a stolen session could use it
 * as a relay. The message carries no credentials and no reset tokens — a diagnostic that prints the
 * SMTP password in the body is a leak with a helpful subject line.
 */
final class MailDiagnosticService
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @throws RuntimeException When the actor has no live step-up verification.
     */
    public function sendTestEmail(Actor $actor, string $recipient, int $now, string $locale = 'en'): string
    {
        $this->authorizer->authorize($actor, 'admin.mail.test', 'settings');

        if (!$actor->hasValidSudo($now)) {
            throw new RuntimeException('Step-up verification is required to send a test email.');
        }

        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('The test recipient is not a valid address.');
        }

        $message = new EmailMessage(
            to: $recipient,
            subject: 'Test email from your Q&A CMS',
            textBody: "This is a test message sent from the Admin mail diagnostics.\n"
                . "No account data, credentials or reset links are included in this message.\n",
            locale: $locale,
            priority: EmailMessage::PRIORITY_HIGH,
            headers: ['Auto-Submitted' => 'auto-generated'],
        );

        return $this->mailer->sendNow($message);
    }

    /**
     * A masked summary of what an operator would see: the transport's id only, never the message or
     * the configuration.
     */
    public function describeResult(string $transportId): string
    {
        return 'Test email accepted by the transport (id ' . $transportId . ').';
    }
}
