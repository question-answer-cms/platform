<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\MailTransport;

/**
 * Accepts messages and discards them.
 *
 * Used by tests and by an installation that has deliberately turned mail off. It reports a stable
 * ID so the mailer's contract is satisfied and a caller cannot tell the difference from a real
 * transport — which is what makes it safe to use in a staging environment without special cases.
 */
final class NullTransport implements MailTransport
{
    private int $counter = 0;

    public function name(): string
    {
        return 'null';
    }

    public function send(EmailMessage $message): string
    {
        $this->counter++;

        return 'null-' . $this->counter;
    }
}
