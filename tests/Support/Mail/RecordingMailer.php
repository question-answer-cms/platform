<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Mail;

use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\Mailer;

/**
 * A mailer that records what would have been queued.
 */
final class RecordingMailer implements Mailer
{
    /**
     * @var list<EmailMessage>
     */
    public array $queued = [];

    public function queue(EmailMessage $message): string
    {
        $this->queued[] = $message;

        return 'queued-' . count($this->queued);
    }

    public function sendNow(EmailMessage $message): string
    {
        $this->queued[] = $message;

        return 'sent-' . count($this->queued);
    }
}
