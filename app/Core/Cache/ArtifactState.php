<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

/**
 * Immutable snapshot of one registered generated artifact (PERF-005, ADR 0003 D5).
 */
final readonly class ArtifactState
{
    public const KIND_SITEMAP = 'sitemap';
    public const KIND_FEED = 'feed';
    public const KIND_LLMS = 'llms';
    public const KIND_MARKDOWN = 'markdown';
    public const KIND_SOCIAL_CARD = 'social_card';

    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $id,
        public string $kind,
        public array $tags,
        public ?string $locale,
        public string $revision,
        public string $payload,
        public bool $stale,
        public bool $purged,
        public bool $purgeOnHide,
        public ?string $lastError = null,
    ) {
    }

    public function withStale(bool $purgeImmediately): self
    {
        $purged = $this->purged || ($purgeImmediately && $this->purgeOnHide);

        return new self(
            id: $this->id,
            kind: $this->kind,
            tags: $this->tags,
            locale: $this->locale,
            revision: $this->revision,
            payload: $purged ? '' : $this->payload,
            stale: true,
            purged: $purged,
            purgeOnHide: $this->purgeOnHide,
            lastError: $this->lastError,
        );
    }

    public function withWarmed(string $revision, string $payload): self
    {
        return new self(
            id: $this->id,
            kind: $this->kind,
            tags: $this->tags,
            locale: $this->locale,
            revision: $revision,
            payload: $payload,
            stale: false,
            purged: false,
            purgeOnHide: $this->purgeOnHide,
            lastError: null,
        );
    }

    public function withWarmError(string $error): self
    {
        return new self(
            id: $this->id,
            kind: $this->kind,
            tags: $this->tags,
            locale: $this->locale,
            revision: $this->revision,
            payload: $this->payload,
            stale: true,
            purged: $this->purged,
            purgeOnHide: $this->purgeOnHide,
            lastError: $error,
        );
    }
}
