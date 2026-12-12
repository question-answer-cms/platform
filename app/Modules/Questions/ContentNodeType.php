<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * The five kinds of content node.
 *
 * A question is the root of a thread; everything else hangs beneath one. The enum exists so the
 * rules table can be exhaustive: a new type without a parent rule is a compile-time gap rather than
 * a runtime surprise.
 */
enum ContentNodeType: string
{
    case Question = 'question';
    case Answer = 'answer';
    case Clarification = 'clarification';
    case Comment = 'comment';
    case Reply = 'reply';

    public function isRoot(): bool
    {
        return $this === self::Question;
    }

    /**
     * The deepest level this type may occupy, counting the question as zero.
     */
    public function maxDepth(): int
    {
        return match ($this) {
            self::Question => 0,
            self::Answer => 1,
            self::Clarification => 3,
            self::Comment => 4,
            self::Reply => 5,
        };
    }
}
