<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\MailTransport;

/**
 * Writes messages to the application log instead of sending them — for development and staging.
 *
 * **The log is redacted.** A reset link is a credential for one use, and a log is the least protected
 * store in the application: it is copied to support tickets, shipped to aggregators and read by
 * people who have no business holding a live token. Recipients are masked to their domain, and any
 * query parameter that looks like a token is replaced, so an operator can see *that* a message was
 * "sent" without being able to use it.
 *
 * The full body never appears; a hash of its length and the transport ID are enough to correlate.
 */
final class LogTransport implements MailTransport
{
    // The separator is not part of the match, so replacing the value keeps the query readable.
    private const TOKEN_PARAMETERS = '/(?<=[?&])(token|key|code|signature|sig|expires|reset|verify)=[^&\s]+/i';

    public function __construct(
        private readonly Logger $logger,
    ) {
    }

    public function name(): string
    {
        return 'log';
    }

    public function send(EmailMessage $message): string
    {
        $id = 'log-' . bin2hex(random_bytes(8));

        $this->logger->info('mail delivered to the log transport', [
            'transport_id' => $id,
            'to' => $this->maskAddress($message->to),
            'subject' => $this->redact($message->subject),
            'priority' => $message->priority,
            'locale' => $message->locale,
            'text_bytes' => strlen($message->textBody),
            'has_html' => $message->htmlBody !== null,
        ]);

        return $id;
    }

    public function redact(string $value): string
    {
        return preg_replace(self::TOKEN_PARAMETERS, '$1=[REDACTED]', $value) ?? $value;
    }

    public function maskAddress(string $address): string
    {
        $at = strrpos($address, '@');

        if ($at === false) {
            return '[REDACTED]';
        }

        return '***@' . substr($address, $at + 1);
    }
}
