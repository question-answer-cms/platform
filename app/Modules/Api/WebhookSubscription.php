<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Immutable registered webhook subscription with SecretBox-encrypted signing secret (API-005).
 */
final readonly class WebhookSubscription
{
    public const EVENT_PUBLISH = 'content.published';
    public const EVENT_ANSWER = 'answer.created';
    public const EVENT_MODERATION = 'moderation.action';

    /** @var list<string> */
    public const ALLOWED_EVENTS = [
        self::EVENT_PUBLISH,
        self::EVENT_ANSWER,
        self::EVENT_MODERATION,
    ];

    /**
     * @param list<string> $events
     */
    public function __construct(
        public string $id,
        public string $url,
        public array $events,
        public string $encryptedSecret,
        public bool $active = true,
        public int $createdAt = 0,
    ) {
    }
}
