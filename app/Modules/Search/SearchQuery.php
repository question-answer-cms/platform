<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

/**
 * A search request with ranking filters and keyset pagination (SEARCH-002).
 *
 * Every filter is validated here and refused when unknown, so a typo does not silently mean "no
 * filter". The cursor is opaque and produced by the previous page; the caller never constructs one.
 */
final readonly class SearchQuery
{
    public const STATUSES = ['any', 'published', 'draft', 'moderated', 'deleted'];

    public const ANSWERED = ['any', 'answered', 'unanswered'];

    /**
     * @throws SearchRejected
     */
    public function __construct(
        public string $text,
        public ?string $topic = null,
        public string $status = 'any',
        public ?string $createdAfter = null,
        public ?string $createdBefore = null,
        public string $answered = 'any',
        public int $limit = 20,
        public ?string $cursor = null,
        public ?string $locale = null,
    ) {
        if ($this->locale !== null) {
            LocaleTextNormalizer::canonicalLocale($this->locale);
        }

        if ($this->topic !== null && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $this->topic) !== 1) {
            throw SearchRejected::because('the topic filter is not a valid slug');
        }

        if (!in_array($this->status, self::STATUSES, true)) {
            throw SearchRejected::because('unknown status filter');
        }

        if (!in_array($this->answered, self::ANSWERED, true)) {
            throw SearchRejected::because('unknown answered filter');
        }

        if ($this->createdAfter !== null) {
            self::assertDate($this->createdAfter);
        }

        if ($this->createdBefore !== null) {
            self::assertDate($this->createdBefore);
        }

        if ($this->createdAfter !== null && $this->createdBefore !== null && $this->createdAfter > $this->createdBefore) {
            throw SearchRejected::because('the date range is empty');
        }
    }

    /**
     * @throws SearchRejected
     */
    private static function assertDate(string $value): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw SearchRejected::because('a date filter must be a real YYYY-MM-DD date');
        }
    }
}
