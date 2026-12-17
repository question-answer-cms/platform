<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * Atomic artifact recompiler invoked on extension lifecycle transitions (EXT-002).
 *
 * A failed recompile MUST leave the previous compiled build serving untouched.
 */
interface ArtifactRecompiler
{
    /**
     * Atomically compile and publish a new build for the given active extension manifests.
     *
     * @param list<ExtensionManifest> $activeManifests
     *
     * @return string Newly published build identifier.
     *
     * @throws \Throwable When compilation or validation fails; previous build stays active.
     */
    public function recompile(array $activeManifests): string;

    public function currentBuildId(): ?string;
}
