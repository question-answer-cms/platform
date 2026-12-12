<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\Mailer;
use QuestionAnswer\Contracts\Mail\MailTransport;
use QuestionAnswer\Contracts\Security\RateLimiter;
use RuntimeException;

/**
 * Queues transactional mail, with a synchronous path reserved for diagnostics.
 *
 * `queue()` never touches SMTP: an HTTP request must not block on a handshake, and a password-reset
 * response must take the same time whether or not the address exists. It seals the message and
 * dispatches one job.
 *
 * **The message ID is generated here, before dispatch**, because the payload is bound to it as
 * associated data. Binding to a database-assigned job ID would mean encrypting after the insert,
 * which is a window in which the row exists with a plaintext or an unbound payload.
 *
 * The recipient rate limit runs before the dispatch, so a compromised account cannot fill the queue
 * with a thousand messages to one address even though none of them has been delivered yet.
 */
final class QueuedMailer implements Mailer
{
    public const JOB_TYPE = 'mail.deliver';

    public const RECIPIENT_MAX = 20;

    public const RECIPIENT_WINDOW = 3600;

    public function __construct(
        private readonly JobDispatcher $jobs,
        private readonly MailTransport $transport,
        private readonly RateLimiter $limiter,
        private readonly EncryptedMailPayload $payload,
    ) {
    }

    public function queue(EmailMessage $message): string
    {
        $this->assertWithinRecipientLimit($message->to);

        $messageId = bin2hex(random_bytes(16));

        $this->jobs->dispatch(new Job(
            type: self::JOB_TYPE,
            payload: [
                'message_id' => $messageId,
                'envelope' => $this->payload->seal($messageId, MessagePayload::toArray($message)),
            ],
            priority: $this->priority($message),
        ));

        return $messageId;
    }

    public function sendNow(EmailMessage $message): string
    {
        // No recipient limit: this path exists for an operator's test email, and refusing it would
        // make the diagnostic useless in exactly the situation where it is needed.
        return $this->transport->send($message);
    }

    private function assertWithinRecipientLimit(string $recipient): void
    {
        $result = $this->limiter->hit(
            'mail:recipient:' . mb_strtolower(trim($recipient)),
            self::RECIPIENT_MAX,
            self::RECIPIENT_WINDOW,
        );

        if (!$result['allowed']) {
            throw new RuntimeException('Too many messages to this recipient; try again later.');
        }
    }

    private function priority(EmailMessage $message): int
    {
        return match ($message->priority) {
            EmailMessage::PRIORITY_HIGH => Job::PRIORITY_HIGH,
            EmailMessage::PRIORITY_LOW => Job::PRIORITY_LOW,
            default => Job::PRIORITY_NORMAL,
        };
    }
}
