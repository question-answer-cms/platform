<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Bootstrap;

use RuntimeException;

/**
 * Raised when the application cannot boot because a build artifact is absent.
 *
 * This is a deployment state, not a programming error: a release ZIP arrives with
 * its compiled artifacts, and a source checkout has none until the build step runs.
 * The entry points catch it and render the install-required page.
 */
final class CompiledArtifactMissing extends RuntimeException
{
}
