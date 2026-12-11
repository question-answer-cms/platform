<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;
use QuestionAnswer\Contracts\Mail\MailTransport;
use RuntimeException;

/**
 * Delivers a queued message: open the envelope, rebuild the message, hand it to the transport.
 *
 * Every failure throws, so the job runner's retry and dead-letter machinery applies rather than a
 * message being silently dropped. A payload that cannot be opened — the wrong message ID, a
 * tampered envelope, a rotated-away key — is a **permanent** failure: retrying cannot fix it, and
 * the runner will dead-letter it after the attempts are spent.
 */
final class MailDeliveryHandler implements JobHandler
{
    public function __construct(
        private readonly EncryptedMailPayload $payload,
        private readonly MailTransport $transport,
    ) {
    }

    public function supports(): string
    {
        return QueuedMailer::JOB_TYPE;
    }

    public function handle(Job $job): void
    {
        $messageId = $job->payload['message_id'] ?? null;
        $envelope = $job->payload['envelope'] ?? null;

        if (!is_string($messageId) || $messageId === '' || !is_string($envelope) || $envelope === '') {
            throw new RuntimeException('The queued message payload is incomplete.');
        }

        $message = $this->payload->open($messageId, $envelope);

        $this->transport->send($message);
    }
}
