<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

use RuntimeException;

/**
 * A catalogue that cannot be built.
 *
 * These are build failures, not runtime errors: a locale whose catalogue is missing a key the
 * default locale provides would fall back at request time, which hides the omission until a
 * user sees an untranslated string in production.
 */
final class CatalogueBuildFailed extends RuntimeException
{
}
