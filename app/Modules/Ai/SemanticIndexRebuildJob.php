<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use Closure;
use InvalidArgumentException;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;

/**
 * Bounded background job that rebuilds database-stored semantic embeddings across
 * small batches suitable for shared-hosting execution limits (AI-006).
 *
 * - Off by default (`enabled = false`): does nothing when disabled.
 * - Strictly caps each batch to `maxBatchSize` (1..200) and reports `remainingCount`
 *   and `hasMore` for resumable execution.
 * - Never embeds non-public/hidden documents (`isPublic === false`), and deletes any
 *   stale embedding for hidden content (SEC-D-04).
 */
final class SemanticIndexRebuildJob implements JobHandler
{
    public const JOB_TYPE = 'ai.semantic.rebuild_batch';
    public const DEFAULT_MAX_BATCH_SIZE = 50;
    public const MAX_BATCH_CEILING = 200;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @var Closure(int, int): list<SemanticIndexDocument>|null
     */
    private readonly ?Closure $documentLoader;

    /**
     * @param (callable(int, int): list<SemanticIndexDocument>)|null $documentLoader
     * @param (callable(): int)|null                                 $clock
     */
    public function __construct(
        private readonly AiEmbeddingProvider $embeddingProvider,
        private readonly AiEmbeddingStore $store,
        private readonly bool $enabled = false,
        private readonly int $maxBatchSize = self::DEFAULT_MAX_BATCH_SIZE,
        ?callable $documentLoader = null,
        ?callable $clock = null,
    ) {
        if ($this->maxBatchSize < 1 || $this->maxBatchSize > self::MAX_BATCH_CEILING) {
            throw new InvalidArgumentException(sprintf(
                'maxBatchSize must be between 1 and %d.',
                self::MAX_BATCH_CEILING,
            ));
        }

        $this->documentLoader = $documentLoader !== null ? Closure::fromCallable($documentLoader) : null;
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->embeddingProvider->isEnabled();
    }

    public function maxBatchSize(): int
    {
        return $this->maxBatchSize;
    }

    public function handle(Job $job): void
    {
        if (!$this->isEnabled() || $this->documentLoader === null) {
            return;
        }

        $offset = is_int($job->payload['offset'] ?? null) && $job->payload['offset'] >= 0
            ? $job->payload['offset']
            : 0;
        $documents = ($this->documentLoader)($offset, $this->maxBatchSize);
        $this->runBatch($documents, 0);
    }

    /**
     * Process at most `$this->maxBatchSize` documents starting from `$offset`.
     *
     * @param list<SemanticIndexDocument> $documents
     */
    public function runBatch(array $documents, int $offset = 0): SemanticRebuildBatchResult
    {
        if (!$this->isEnabled()) {
            return new SemanticRebuildBatchResult(skipped: true);
        }

        if ($offset < 0) {
            throw new InvalidArgumentException('Batch offset must be >= 0.');
        }

        $total = count($documents);
        if ($offset >= $total) {
            return new SemanticRebuildBatchResult(skipped: false, processedCount: 0, remainingCount: 0, hasMore: false);
        }

        $slice = array_slice($documents, $offset, $this->maxBatchSize);
        $processed = 0;
        $skippedHidden = 0;
        $now = ($this->clock)();
        $model = $this->embeddingProvider->modelId();

        foreach ($slice as $doc) {
            if (!$doc->isPublic) {
                $this->store->deleteByContentId($doc->contentId);
                $skippedHidden++;
                continue;
            }

            $text = $doc->indexableText();
            if ($text === '') {
                continue;
            }

            $values = $this->embeddingProvider->embed($text);
            $vector = new AiEmbeddingVector(
                contentId: $doc->contentId,
                locale: $doc->locale,
                model: $model,
                values: $values,
                contentHash: hash('sha256', $text),
                updatedAt: $now,
            );
            $this->store->upsert($vector);
            $processed++;
        }

        $nextOffset = $offset + count($slice);
        $remaining = max(0, $total - $nextOffset);

        return new SemanticRebuildBatchResult(
            skipped: false,
            processedCount: $processed,
            skippedHiddenCount: $skippedHidden,
            remainingCount: $remaining,
            hasMore: $remaining > 0,
        );
    }
}
