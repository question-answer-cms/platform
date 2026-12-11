<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use JsonException;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Security\SecretBox;
use RuntimeException;

/**
 * The encrypted payload that sits in the job row.
 *
 * A queued message can carry a single-use link — a password reset, an email change — and a plain
 * job payload would put that link in every database dump, backup and replica. So the payload is
 * sealed with `SecretBox` and **bound to the message's tracking ID as associated data**: the
 * ciphertext is only useful in the row that names it, and copying it into another job makes it
 * undecryptable rather than replayable.
 *
 * The envelope is deleted when the job completes, fails permanently or expires; that deletion is the
 * job runner's `complete()`/dead-letter path, not this class.
 */
final class EncryptedMailPayload
{
    public function __construct(
        private readonly SecretBox $box,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function seal(string $messageId, array $payload): string
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new RuntimeException('The queued message could not be encoded.');
        }

        return $this->box->encrypt($json, $this->associatedData($messageId));
    }

    public function open(string $messageId, string $envelope): EmailMessage
    {
        $json = $this->box->decrypt($envelope, $this->associatedData($messageId));

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The queued message could not be decoded.');
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('The queued message is malformed.');
        }

        /** @var array<string, mixed> $decoded */
        return MessagePayload::fromArray($decoded);
    }

    /**
     * The binding: a payload sealed for one message ID cannot be opened for another.
     */
    private function associatedData(string $messageId): string
    {
        return 'mail:' . $messageId;
    }
}
