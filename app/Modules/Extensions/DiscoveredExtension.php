<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * A validated extension discovered in extensions/ at install/build time (EXT-001).
 */
final readonly class DiscoveredExtension
{
    public function __construct(
        public ExtensionManifest $manifest,
        public string $directory,
        public string $manifestPath,
    ) {
    }
}
