<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;
use QuestionAnswer\Contracts\Logging\Logger;
use RuntimeException;

/**
 * Executes queued IndexNow batch submission jobs through the SSRF-guarded OutboundHttpClient (SEO-008).
 *
 * Retryable failures (HTTP 429, 5xx, transport/timeout errors) throw `RuntimeException`
 * so the job runner retries with backoff without ever blocking content publishing.
 */
final class IndexNowJobHandler implements JobHandler
{
    private const MAX_RESPONSE_BYTES = 16384;

    public function __construct(
        private readonly IndexNowConfig $config,
        private readonly OutboundHttpClient $httpClient,
        private readonly ?Logger $logger = null,
    ) {
    }

    public function supports(): string
    {
        return IndexNowPublisher::JOB_TYPE;
    }

    public function handle(Job $job): void
    {
        if (!$this->config->enabled) {
            return;
        }

        $rawUrls = $job->payload['urls'] ?? null;

        if (!is_array($rawUrls) || $rawUrls === []) {
            return;
        }

        $urls = [];

        foreach ($rawUrls as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }

            if (
                preg_match('/[\x00-\x1f\x7f\s]/', $candidate) === 1
                || (!str_starts_with($candidate, $this->config->siteBaseUrl . '/') && $candidate !== $this->config->siteBaseUrl)
            ) {
                continue;
            }

            $urls[] = $candidate;

            if (count($urls) >= $this->config->maxUrlsPerBatch) {
                break;
            }
        }

        if ($urls === []) {
            return;
        }

        $payload = json_encode(
            [
                'host' => $this->config->host,
                'key' => $this->config->key,
                'keyLocation' => $this->config->keyLocationUrl(),
                'urlList' => $urls,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );

        $response = $this->httpClient->send(
            method: 'POST',
            url: $this->config->endpointUrl,
            headers: [
                'Content-Type' => 'application/json; charset=utf-8',
                'Accept' => 'application/json',
            ],
            body: $payload,
            timeoutSec: $this->config->timeoutSec,
            maxBodyBytes: self::MAX_RESPONSE_BYTES,
        );

        if ($response->status === 200 || $response->status === 202) {
            return;
        }

        if ($response->status === 429 || $response->status >= 500) {
            $this->logger?->warning('IndexNow submission returned retryable status.', [
                'status' => $response->status,
                'url_count' => count($urls),
            ]);

            throw new RuntimeException(sprintf(
                'IndexNow submission failed with retryable HTTP status %d.',
                $response->status
            ));
        }

        $this->logger?->error('IndexNow submission rejected with non-retryable status.', [
            'status' => $response->status,
            'url_count' => count($urls),
        ]);
    }
}
