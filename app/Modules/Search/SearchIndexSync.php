<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Jobs\JobHandler;
use RuntimeException;

/**
 * Keeps the FULLTEXT search index and search result caches coherent on content mutations (SEARCH-003).
 *
 * - Publishing and editing update content_nodes (and its InnoDB FULLTEXT index) inside the same
 *   transaction by default, or enqueue a bounded reindex job eligible within MAX_SYNC_DELAY_SECONDS
 *   (60s) when deferred execution is requested.
 * - Hiding content (moderated, private, unlisted, deleted) is ALWAYS synchronous and never deferred
 *   to a background job: hidden content leaves search results and invalidates caches at once (SEC-D-04).
 */
final class SearchIndexSync implements JobHandler
{
    public const JOB_TYPE = 'search.reindex_node';

    public const MAX_SYNC_DELAY_SECONDS = 60;

    public const TAG_SEARCH_ALL = 'search:results';

    /** @var list<string> */
    public const HIDE_REASONS = ['moderated', 'private', 'unlisted', 'deleted'];

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
        private readonly TaggedCache $cache,
        private readonly ?InvalidationBus $invalidationBus = null,
        private readonly ?JobDispatcher $jobs = null,
    ) {
    }

    /**
     * Publish a content node into the public search index.
     *
     * @throws SearchRejected When the node identifier, locale or delay is invalid.
     */
    public function publish(
        string $nodeId,
        ?string $title,
        string $bodyText,
        string $locale,
        bool $asyncReindex = false,
        int $delaySec = 0,
    ): ?string {
        $this->assertValidNodeAndLocale($nodeId, $locale);

        if ($asyncReindex && $this->jobs !== null) {
            return $this->enqueueReindex('publish', $nodeId, $title, $bodyText, $locale, $delaySec);
        }

        $this->transactions->run(function () use ($nodeId, $title, $bodyText): void {
            $this->connection->execute(
                "UPDATE content_nodes SET title = ?, body_text = ?, status = 'published', "
                . "visibility = 'public', deleted_at = NULL, updated_at = NOW(6) WHERE id = ?",
                [$title, $bodyText, $nodeId]
            );
        });

        $this->invalidate($nodeId, $locale, ['title', 'body', 'status', 'visibility'], false);

        return null;
    }

    /**
     * Update an existing content node in the search index.
     *
     * @throws SearchRejected When the node identifier, locale or delay is invalid.
     */
    public function edit(
        string $nodeId,
        ?string $title,
        string $bodyText,
        string $locale,
        bool $asyncReindex = false,
        int $delaySec = 0,
    ): ?string {
        $this->assertValidNodeAndLocale($nodeId, $locale);

        if ($asyncReindex && $this->jobs !== null) {
            return $this->enqueueReindex('edit', $nodeId, $title, $bodyText, $locale, $delaySec);
        }

        $this->transactions->run(function () use ($nodeId, $title, $bodyText): void {
            if ($title !== null) {
                $this->connection->execute(
                    'UPDATE content_nodes SET title = ?, body_text = ?, updated_at = NOW(6) WHERE id = ?',
                    [$title, $bodyText, $nodeId]
                );
            } else {
                $this->connection->execute(
                    'UPDATE content_nodes SET body_text = ?, updated_at = NOW(6) WHERE id = ?',
                    [$bodyText, $nodeId]
                );
            }
        });

        $this->invalidate($nodeId, $locale, ['title', 'body'], false);

        return null;
    }

    /**
     * Hide a content node from public search results immediately and synchronously (SEC-D-04).
     *
     * Never deferred to a background job: once hide() returns, the row is excluded by SQL
     * predicates and every cached search result tagged with this node or locale is invalidated.
     *
     * @throws SearchRejected When the node identifier, locale or hide reason is invalid.
     */
    public function hide(string $nodeId, string $locale, string $reason = 'moderated'): void
    {
        $this->assertValidNodeAndLocale($nodeId, $locale);

        if (!in_array($reason, self::HIDE_REASONS, true)) {
            throw SearchRejected::because('unknown hide reason');
        }

        $this->transactions->run(function () use ($nodeId, $reason): void {
            match ($reason) {
                'moderated' => $this->connection->execute(
                    "UPDATE content_nodes SET status = 'moderated', updated_at = NOW(6) WHERE id = ?",
                    [$nodeId]
                ),
                'private' => $this->connection->execute(
                    "UPDATE content_nodes SET visibility = 'private', updated_at = NOW(6) WHERE id = ?",
                    [$nodeId]
                ),
                'unlisted' => $this->connection->execute(
                    "UPDATE content_nodes SET visibility = 'unlisted', updated_at = NOW(6) WHERE id = ?",
                    [$nodeId]
                ),
                'deleted' => $this->connection->execute(
                    "UPDATE content_nodes SET status = 'deleted', deleted_at = NOW(6), "
                    . 'updated_at = NOW(6) WHERE id = ?',
                    [$nodeId]
                ),
            };
        });

        $this->invalidate($nodeId, $locale, ['status', 'visibility'], true);
    }

    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    /**
     * Execute a queued search reindex job for a publish or edit mutation.
     *
     * @throws RuntimeException When the job payload is malformed or unsupported.
     */
    public function handle(Job $job): void
    {
        if ($job->type !== self::JOB_TYPE) {
            throw new RuntimeException(sprintf('Unsupported job type "%s".', $job->type));
        }

        $payload = $job->payload;
        $action = $payload['action'] ?? null;
        $nodeId = $payload['nodeId'] ?? null;
        $bodyText = $payload['bodyText'] ?? null;
        $locale = $payload['locale'] ?? null;
        $title = $payload['title'] ?? null;

        if (
            !is_string($action)
            || !in_array($action, ['publish', 'edit'], true)
            || !is_string($nodeId)
            || trim($nodeId) === ''
            || !is_string($bodyText)
            || !is_string($locale)
            || trim($locale) === ''
            || ($title !== null && !is_string($title))
        ) {
            throw new RuntimeException('Malformed search reindex job payload.');
        }

        if ($action === 'publish') {
            $this->publish($nodeId, $title, $bodyText, $locale, asyncReindex: false);

            return;
        }

        $this->edit($nodeId, $title, $bodyText, $locale, asyncReindex: false);
    }

    /**
     * @return list<string>
     */
    public static function tagsFor(string $nodeId, string $locale): array
    {
        return [
            self::TAG_SEARCH_ALL,
            'search:locale:' . $locale,
            'search:node:' . $nodeId,
        ];
    }

    /**
     * @throws SearchRejected
     */
    private function enqueueReindex(
        string $action,
        string $nodeId,
        ?string $title,
        string $bodyText,
        string $locale,
        int $delaySec,
    ): string {
        if ($delaySec < 0 || $delaySec > self::MAX_SYNC_DELAY_SECONDS) {
            throw SearchRejected::because(
                'search reindex delay must be between 0 and ' . self::MAX_SYNC_DELAY_SECONDS . ' seconds'
            );
        }

        if ($this->jobs === null) {
            throw new RuntimeException('JobDispatcher is required for asynchronous search reindexing.');
        }

        return $this->jobs->dispatch(new Job(
            type: self::JOB_TYPE,
            payload: [
                'action' => $action,
                'nodeId' => $nodeId,
                'title' => $title,
                'bodyText' => $bodyText,
                'locale' => $locale,
            ],
            priority: Job::PRIORITY_HIGH,
            delaySec: $delaySec,
            maxAttempts: 3,
        ));
    }

    /**
     * @param list<string> $changedFields
     */
    private function invalidate(
        string $nodeId,
        string $locale,
        array $changedFields,
        bool $becameNonPublic,
    ): void {
        $this->cache->invalidateTags(self::tagsFor($nodeId, $locale));

        $this->invalidationBus?->publish(new ResourceChange(
            resourceType: 'content_node',
            resourceId: $nodeId,
            locales: [$locale],
            changedFields: $changedFields,
            becameNonPublic: $becameNonPublic,
        ));
    }

    /**
     * @throws SearchRejected
     */
    private function assertValidNodeAndLocale(string $nodeId, string $locale): void
    {
        if (trim($nodeId) === '') {
            throw SearchRejected::because('node identifier must not be empty');
        }

        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $locale) !== 1) {
            throw SearchRejected::because('locale tag is not valid');
        }
    }
}
