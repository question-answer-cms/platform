<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use QuestionAnswer\Contracts\Mail\EmailMessage;

/**
 * Converts a validated message to and from the array that goes into a job payload.
 *
 * The message object is the only thing allowed to decide whether an address or a subject is valid,
 * so this round trip reconstructs it through the constructor rather than trusting the stored array.
 * A payload that has been tampered with in the queue therefore fails at the same validation an
 * outbound message would.
 */
final class MessagePayload
{
    /**
     * @return array<string, mixed>
     */
    public static function toArray(EmailMessage $message): array
    {
        return [
            'to' => $message->to,
            'subject' => $message->subject,
            'text' => $message->textBody,
            'html' => $message->htmlBody,
            'locale' => $message->locale,
            'priority' => $message->priority,
            'to_name' => $message->toName,
            'reply_to' => $message->replyTo,
            'headers' => $message->headers,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): EmailMessage
    {
        return new EmailMessage(
            to: (string) ($payload['to'] ?? ''),
            subject: (string) ($payload['subject'] ?? ''),
            textBody: (string) ($payload['text'] ?? ''),
            htmlBody: isset($payload['html']) && is_string($payload['html']) ? $payload['html'] : null,
            locale: (string) ($payload['locale'] ?? 'en'),
            priority: (string) ($payload['priority'] ?? 'normal'),
            toName: isset($payload['to_name']) && is_string($payload['to_name']) ? $payload['to_name'] : null,
            replyTo: isset($payload['reply_to']) && is_string($payload['reply_to']) ? $payload['reply_to'] : null,
            headers: is_array($payload['headers'] ?? null) ? $payload['headers'] : [],
        );
    }
}
