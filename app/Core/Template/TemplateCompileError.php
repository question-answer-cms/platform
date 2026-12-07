<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Template;

use RuntimeException;

/**
 * A template refused at compilation time.
 *
 * Templates compile at deploy time (ADR 0004 D2), so this is a build failure rather than
 * a runtime error: a template that reaches production has already been proved to send
 * every value through an approved sink.
 */
final class TemplateCompileError extends RuntimeException
{
}
