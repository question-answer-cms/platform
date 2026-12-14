<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * The notification types a user can opt out of.
 *
 * A closed set, matching the schema's CHECK: a type that is not listed cannot be stored, so an opt-out
 * cannot be silently written for a typo.
 */
final class NotificationType
{
    public const ANSWER = 'answer';

    public const ACCEPTED = 'accepted';

    public const MENTION = 'mention';

    /**
     * @var list<string>
     */
    public const ALL = [self::ANSWER, self::ACCEPTED, self::MENTION];

    public function __construct(
        public readonly string $value,
    ) {
        if (!in_array($value, self::ALL, true)) {
            throw new \InvalidArgumentException('Unknown notification type: ' . $value);
        }
    }
}
