<?php

declare(strict_types=1);

namespace QuestionAnswer\Extensions\SampleBadges;

/**
 * Route handler for GET /badges (sample-badges.index).
 */
final readonly class BadgeController
{
    public function __construct(
        private BadgeCatalog $catalog,
    ) {
    }

    /**
     * @return array{status: int, locale: string, badges: list<array{slug: string, title: string, description: string}>}
     */
    public function index(string $locale = 'en'): array
    {
        return [
            'status' => 200,
            'locale' => $locale,
            'badges' => $this->catalog->all($locale),
        ];
    }
}
