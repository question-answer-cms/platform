<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Content\ContentBlock;

/**
 * A validated answer body.
 *
 * The locale is not here: an answer belongs to its question's thread and inherits the question's
 * locale. Letting a caller choose one would allow an English answer in a German thread, which breaks
 * both the thread's language and every cache key that assumes one locale per thread.
 */
final readonly class AnswerInput
{
    public const MAX_BLOCKS = 100;

    /**
     * @param list<ContentBlock> $blocks
     *
     * @throws QuestionRejected When the body is empty or malformed.
     */
    public function __construct(
        public array $blocks,
    ) {
        if ($this->blocks === []) {
            throw QuestionRejected::because('an answer needs a body');
        }

        if (count($this->blocks) > self::MAX_BLOCKS) {
            throw QuestionRejected::because('an answer may have at most ' . self::MAX_BLOCKS . ' blocks');
        }
    }
}
