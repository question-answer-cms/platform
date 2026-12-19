<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use RuntimeException;

/**
 * Exception thrown when an actor is not permitted to create or review an AI draft (AI-003, SEC-E-02).
 */
final class AiDraftAccessDenied extends RuntimeException
{
}
