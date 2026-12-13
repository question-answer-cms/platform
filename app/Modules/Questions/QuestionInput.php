<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Content\ContentBlock;

/**
 * A validated question draft: what the author submitted, once it is known to be well-formed.
 *
 * Validation happens here rather than in the service or the controller so that every entry point —
 * web form, REST, import — meets the same rules, and so a caller holding a `QuestionInput` can rely
 * on its invariants.
 */
final readonly class QuestionInput
{
    public const MIN_TITLE = 8;

    public const MAX_TITLE = 200;

    public const MAX_BLOCKS = 100;

    /**
     * @param list<ContentBlock> $blocks
     *
     * @throws QuestionRejected When the title, blocks, locale or slug are not usable.
     */
    public function __construct(
        public string $title,
        public array $blocks,
        public string $locale,
        public ?string $slug = null,
    ) {
        $this->assertTitle();
        $this->assertBlocks();
        $this->assertLocale();
    }

    private function assertTitle(): void
    {
        $length = mb_strlen(trim($this->title));

        if ($length < self::MIN_TITLE) {
            throw QuestionRejected::because('a title needs at least ' . self::MIN_TITLE . ' characters');
        }

        if ($length > self::MAX_TITLE) {
            throw QuestionRejected::because('a title may be at most ' . self::MAX_TITLE . ' characters');
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $this->title) === 1) {
            throw QuestionRejected::because('a title must not contain control characters');
        }
    }

    private function assertBlocks(): void
    {
        if ($this->blocks === []) {
            throw QuestionRejected::because('a question needs a body');
        }

        if (count($this->blocks) > self::MAX_BLOCKS) {
            throw QuestionRejected::because('a question may have at most ' . self::MAX_BLOCKS . ' blocks');
        }
    }

    private function assertLocale(): void
    {
        // BCP 47-ish: a language subtag and optional subtags, ASCII only. The locale is a route and a
        // cache key, so it must not need escaping anywhere.
        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $this->locale) !== 1) {
            throw QuestionRejected::because('the locale is not a valid language tag');
        }
    }
}
