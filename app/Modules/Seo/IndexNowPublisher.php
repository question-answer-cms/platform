<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Logging\Logger;
use Throwable;

/**
 * Enqueues batched IndexNow publication notifications capped at 10,000 URLs (SEO-008, ADR 0002 D10).
 *
 * Publishing is never blocked: queue dispatch failures are caught and logged rather than
 * propagating to the publish request. The IndexNow key is never placed inside job payloads.
 */
final class IndexNowPublisher
{
    public const JOB_TYPE = 'seo.indexnow.submit';

    public function __construct(
        private readonly IndexNowConfig $config,
        private readonly JobDispatcher $dispatcher,
        private readonly ?Logger $logger = null,
    ) {
    }

    /**
     * Filter, deduplicate, and enqueue IndexNow batches for published URLs.
     *
     * @param list<string> $urls Published canonical URLs belonging to the configured site host.
     *
     * @return list<string> Dispatched job IDs (empty when disabled or if dispatch fails).
     */
    public function enqueue(array $urls): array
    {
        if (!$this->config->enabled || $urls === []) {
            return [];
        }

        $valid = [];

        foreach ($urls as $url) {
            $trimmed = trim($url);

            if (
                $trimmed === ''
                || preg_match('/[\x00-\x1f\x7f\s]/', $trimmed) === 1
                || (!str_starts_with($trimmed, $this->config->siteBaseUrl . '/') && $trimmed !== $this->config->siteBaseUrl)
            ) {
                continue;
            }

            $valid[$trimmed] = true;
        }

        if ($valid === []) {
            return [];
        }

        $uniqueUrls = array_keys($valid);
        $jobIds = [];

        $batchSize = max(1, $this->config->maxUrlsPerBatch);

        foreach (array_chunk($uniqueUrls, $batchSize) as $batch) {
            try {
                $jobIds[] = $this->dispatcher->dispatch(new Job(
                    type: self::JOB_TYPE,
                    payload: ['urls' => $batch],
                    priority: Job::PRIORITY_LOW,
                    delaySec: 0,
                    maxAttempts: 5,
                ));
            } catch (Throwable $exception) {
                $this->logger?->warning('IndexNow enqueue failed without blocking publish.', [
                    'batch_size' => count($batch),
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $jobIds;
    }
}
