<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Persistence contract for registered webhook subscriptions (API-005).
 */
interface WebhookSubscriptionStore
{
    public function find(string $id): ?WebhookSubscription;

    /**
     * @return list<WebhookSubscription>
     */
    public function forEvent(string $event): array;

    public function save(WebhookSubscription $subscription): void;

    public function delete(string $id): void;
}
