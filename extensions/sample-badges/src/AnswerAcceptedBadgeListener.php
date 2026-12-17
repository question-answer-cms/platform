<?php

declare(strict_types=1);

namespace QuestionAnswer\Extensions\SampleBadges;

/**
 * Lazy PSR-14 event listener invoked only when an AnswerAccepted event is dispatched.
 */
final class AnswerAcceptedBadgeListener
{
    /** @var list<array{userId: string, badge: string}> */
    private array $awarded = [];

    public function __invoke(object $event): void
    {
        $userId = property_exists($event, 'authorId') && is_string($event->authorId)
            ? $event->authorId
            : 'unknown';

        $this->awarded[] = [
            'userId' => $userId,
            'badge' => 'helpful-answer',
        ];
    }

    /**
     * @return list<array{userId: string, badge: string}>
     */
    public function awarded(): array
    {
        return $this->awarded;
    }
}
