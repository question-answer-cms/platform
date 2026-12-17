<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;

/**
 * Wraps an extension Migration so its version is strictly namespaced by extension ID (EXT-005).
 *
 * Format: "ext:<extensionId>:<localVersion>" (e.g. "ext:acme/analytics:0001"), ensuring
 * extension migrations never collide with core migrations or sibling extensions.
 */
final readonly class NamespacedExtensionMigration implements Migration
{
    private const LOCAL_VERSION_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    private string $namespacedVersion;

    public function __construct(
        private string $extensionId,
        private Migration $inner,
    ) {
        $local = $inner->version();
        if (preg_match(self::LOCAL_VERSION_PATTERN, $local) !== 1) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid extension migration version "%s" in "%s"', $local, $extensionId)
            );
        }

        $this->namespacedVersion = sprintf('ext:%s:%s', $extensionId, $local);
    }

    public function extensionId(): string
    {
        return $this->extensionId;
    }

    public function version(): string
    {
        return $this->namespacedVersion;
    }

    public function description(): string
    {
        return sprintf('[%s] %s', $this->extensionId, $this->inner->description());
    }

    public function isReversible(): bool
    {
        return $this->inner->isReversible();
    }

    public function up(Connection $connection): void
    {
        $this->inner->up($connection);
    }

    public function down(Connection $connection): void
    {
        $this->inner->down($connection);
    }
}
