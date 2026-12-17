<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\SecretBox;
use RuntimeException;

/**
 * Manages administrator-registered webhooks, queued deliveries, HMAC-SHA256 signing,
 * SecretBox secret encryption, SSRF-safe outbound delivery, and bounded retries (API-005).
 */
final class WebhookService
{
    public const JOB_TYPE = 'api.webhook.deliver';
    public const DEFAULT_MAX_ATTEMPTS = 5;
    public const RETRY_BACKOFF_BASE_SECONDS = 30;
    public const MIN_SECRET_BYTES = 16;

    private const PROBLEM_FORBIDDEN = 'https://questionanswer.dev/problems/forbidden';
    private const PROBLEM_VALIDATION = 'https://questionanswer.dev/problems/validation-error';

    private readonly WebhookSigner $signer;

    public function __construct(
        private readonly WebhookSubscriptionStore $store,
        private readonly SecretBox $secretBox,
        private readonly JobDispatcher $jobs,
        private readonly OutboundHttpClient $httpClient,
        private readonly ?AuditLogger $audit = null,
        ?WebhookSigner $signer = null,
    ) {
        $this->signer = $signer ?? new WebhookSigner();
    }

    /**
     * Register a webhook subscription (administrator-only, step-up protected).
     *
     * @param list<string> $events
     *
     * @throws ApiProblemException
     */
    public function register(
        Actor $actor,
        string $id,
        string $url,
        array $events,
        string $secret,
        int $now,
    ): WebhookSubscription {
        if (
            !$actor->isAuthenticated()
            || !$actor->hasRole('admin')
            || $actor->sudoUntil === null
            || $actor->sudoUntil < $now
        ) {
            $this->audit?->record('webhook.register', $actor->userId, 'webhook', $id, 'denied');

            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_FORBIDDEN,
                title: 'Forbidden',
                status: 403,
                detail: 'Administrator role with active step-up verification is required to register webhooks.',
            ));
        }

        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'Webhook ID must be 1-64 safe identifier characters.',
            ));
        }

        $this->assertSafeWebhookUrl($url);

        if ($events === []) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'At least one webhook event must be selected.',
            ));
        }

        $normalizedEvents = array_values(array_unique($events));
        foreach ($normalizedEvents as $event) {
            if (!in_array($event, WebhookSubscription::ALLOWED_EVENTS, true)) {
                throw new ApiProblemException(new ProblemDocument(
                    type: self::PROBLEM_VALIDATION,
                    title: 'Validation Failed',
                    status: 422,
                    detail: sprintf('Unsupported webhook event "%s".', $event),
                ));
            }
        }

        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: sprintf('Webhook signing secret must be at least %d bytes.', self::MIN_SECRET_BYTES),
            ));
        }

        $encryptedSecret = $this->secretBox->encrypt($secret, $this->aad($id));

        $subscription = new WebhookSubscription(
            id: $id,
            url: $url,
            events: $normalizedEvents,
            encryptedSecret: $encryptedSecret,
            active: true,
            createdAt: $now,
        );

        $this->store->save($subscription);
        $this->audit?->record('webhook.register', $actor->userId, 'webhook', $id, 'success', [
            'events' => implode(',', $normalizedEvents),
        ]);

        return $subscription;
    }

    /**
     * Enqueue signed webhook delivery jobs for every active subscription listening to $event.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string> Dispatched job tracking IDs.
     */
    public function enqueueEvent(
        string $event,
        array $payload,
        int $now,
        ?string $deliveryId = null,
    ): array {
        if (!in_array($event, WebhookSubscription::ALLOWED_EVENTS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported webhook event "%s".', $event));
        }

        $jobIds = [];
        foreach ($this->store->forEvent($event) as $subscription) {
            if (!$subscription->active) {
                continue;
            }

            $tracking = $deliveryId ?? ('whd_' . bin2hex(random_bytes(8)));
            $job = new Job(
                type: self::JOB_TYPE,
                payload: [
                    'subscriptionId' => $subscription->id,
                    'deliveryId' => $tracking,
                    'event' => $event,
                    'data' => $payload,
                    'attempt' => 1,
                    'enqueuedAt' => $now,
                ],
                priority: Job::PRIORITY_NORMAL,
                delaySec: 0,
                maxAttempts: self::DEFAULT_MAX_ATTEMPTS,
            );

            $jobIds[] = $this->jobs->dispatch($job);
        }

        return $jobIds;
    }

    /**
     * Execute one queued webhook delivery job through OutboundHttpClient with HMAC-SHA256 signing
     * and bounded exponential-backoff retries on transient failure.
     *
     * @return array{delivered: bool, status: int, retried: bool, attempt: int, blocked: bool}
     */
    public function deliverJob(Job $job, int $now): array
    {
        if ($job->type !== self::JOB_TYPE) {
            throw new InvalidArgumentException(sprintf('Unexpected job type "%s".', $job->type));
        }

        $subscriptionId = is_string($job->payload['subscriptionId'] ?? null) ? $job->payload['subscriptionId'] : '';
        $event = is_string($job->payload['event'] ?? null) ? $job->payload['event'] : '';
        $deliveryId = is_string($job->payload['deliveryId'] ?? null) ? $job->payload['deliveryId'] : '';
        $attempt = is_int($job->payload['attempt'] ?? null) ? max(1, $job->payload['attempt']) : 1;
        $data = is_array($job->payload['data'] ?? null) ? $job->payload['data'] : [];

        $subscription = $this->store->find($subscriptionId);
        if ($subscription === null || !$subscription->active) {
            return ['delivered' => false, 'status' => 0, 'retried' => false, 'attempt' => $attempt, 'blocked' => false];
        }

        $secret = $this->secretBox->decrypt($subscription->encryptedSecret, $this->aad($subscription->id));
        $body = json_encode(
            [
                'id' => $deliveryId,
                'event' => $event,
                'timestamp' => $now,
                'data' => $data,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $signature = $this->signer->sign($secret, $now, $body);
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-QA-Event' => $event,
            'X-QA-Delivery' => $deliveryId,
            WebhookSigner::HEADER_TIMESTAMP => (string) $now,
            WebhookSigner::HEADER_SIGNATURE => $signature,
        ];

        try {
            $response = $this->httpClient->send(
                method: 'POST',
                url: $subscription->url,
                headers: $headers,
                body: $body,
                timeoutSec: 10,
                maxBodyBytes: 65536,
            );
        } catch (InvalidArgumentException) {
            $this->audit?->record('webhook.delivery.blocked', null, 'webhook', $subscription->id, 'denied', [
                'delivery_id' => $deliveryId,
                'reason' => 'disallowed_target',
            ]);

            return ['delivered' => false, 'status' => 0, 'retried' => false, 'attempt' => $attempt, 'blocked' => true];
        } catch (RuntimeException $e) {
            if ($this->isSsrfBlock($e->getMessage())) {
                $this->audit?->record('webhook.delivery.blocked', null, 'webhook', $subscription->id, 'denied', [
                    'delivery_id' => $deliveryId,
                    'reason' => 'ssrf_blocked',
                ]);

                return ['delivered' => false, 'status' => 0, 'retried' => false, 'attempt' => $attempt, 'blocked' => true];
            }

            $retried = $this->scheduleRetryIfAllowed($job, $attempt);

            return ['delivered' => false, 'status' => 0, 'retried' => $retried, 'attempt' => $attempt, 'blocked' => false];
        }

        if ($response->status >= 200 && $response->status < 300) {
            $this->audit?->record('webhook.delivery.succeeded', null, 'webhook', $subscription->id, 'success', [
                'delivery_id' => $deliveryId,
                'status' => $response->status,
                'attempt' => $attempt,
            ]);

            return ['delivered' => true, 'status' => $response->status, 'retried' => false, 'attempt' => $attempt, 'blocked' => false];
        }

        $retried = $this->scheduleRetryIfAllowed($job, $attempt);
        if (!$retried) {
            $this->audit?->record('webhook.delivery.exhausted', null, 'webhook', $subscription->id, 'failed', [
                'delivery_id' => $deliveryId,
                'status' => $response->status,
                'attempt' => $attempt,
            ]);
        }

        return ['delivered' => false, 'status' => $response->status, 'retried' => $retried, 'attempt' => $attempt, 'blocked' => false];
    }

    private function scheduleRetryIfAllowed(Job $job, int $attempt): bool
    {
        if ($attempt >= $job->maxAttempts) {
            return false;
        }

        $nextAttempt = $attempt + 1;
        $delaySec = self::RETRY_BACKOFF_BASE_SECONDS * (1 << ($attempt - 1));
        $nextPayload = $job->payload;
        $nextPayload['attempt'] = $nextAttempt;

        $this->jobs->dispatch(new Job(
            type: $job->type,
            payload: $nextPayload,
            priority: $job->priority,
            delaySec: $delaySec,
            maxAttempts: $job->maxAttempts,
        ));

        return true;
    }

    private function aad(string $subscriptionId): string
    {
        return 'webhook:' . $subscriptionId;
    }

    private function assertSafeWebhookUrl(string $url): void
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'Webhook URL is invalid.',
            ));
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'Webhook URL could not be parsed.',
            ));
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'Webhook URL must use https:// with a public host and no embedded credentials.',
            ));
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'Webhook URL must not target loopback or private addresses.',
            ));
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $isPublic = filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) !== false;

            if (!$isPublic || $this->isCgnatIpv4($host)) {
                throw new ApiProblemException(new ProblemDocument(
                    type: self::PROBLEM_VALIDATION,
                    title: 'Validation Failed',
                    status: 422,
                    detail: 'Webhook URL must not target private, loopback, link-local, or reserved IP ranges.',
                ));
            }
        }
    }

    private function isCgnatIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }

        return ($long & 0xFFC00000) === 0x64400000;
    }

    private function isSsrfBlock(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'private')
            || str_contains($lower, 'loopback')
            || str_contains($lower, 'ssrf')
            || str_contains($lower, 'reserved')
            || str_contains($lower, 'metadata');
    }
}
