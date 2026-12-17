<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * Immutable persisted state of an installed extension (EXT-002).
 */
final readonly class ExtensionRecord
{
    public const STATE_INSTALLED = 'installed';
    public const STATE_ACTIVE = 'active';
    public const STATE_INACTIVE = 'inactive';

    public function __construct(
        public ExtensionManifest $manifest,
        public string $state,
        public string $installedAt,
        public string $updatedAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->state === self::STATE_ACTIVE;
    }

    public function withState(string $state, string $updatedAt): self
    {
        return new self($this->manifest, $state, $this->installedAt, $updatedAt);
    }

    public function withManifest(ExtensionManifest $manifest, string $updatedAt): self
    {
        return new self($manifest, $this->state, $this->installedAt, $updatedAt);
    }
}
