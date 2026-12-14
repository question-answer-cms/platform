<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * A validated citation submission.
 *
 * The URL rule is a **scheme allow-list**: http and https only. A citation is rendered as a link and
 * fed into JSON-LD, so `javascript:` or `data:` in this field is an injection, not a source. Credentials
 * in the URL are refused for the same reason the outbound client refuses them — they end up in logs and
 * in the rendered HTML.
 */
final readonly class CitationInput
{
    public const MAX_URL = 2048;

    public const MAX_TITLE = 300;

    /**
     * @throws QuestionRejected
     */
    public function __construct(
        public string $url,
        public string $title,
        public string $accessedAt,
    ) {
        $url = trim($this->url);

        if ($url === '' || strlen($url) > self::MAX_URL) {
            throw QuestionRejected::because('a citation URL must be 1 to ' . self::MAX_URL . ' characters');
        }

        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw QuestionRejected::because('a citation URL must be absolute');
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw QuestionRejected::because('a citation URL must be http or https');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw QuestionRejected::because('a citation URL must not contain credentials');
        }

        if (preg_match('/[\x00-\x20<>"\']/', $url) === 1) {
            throw QuestionRejected::because('a citation URL contains characters that do not belong in a link');
        }

        $title = trim($this->title);

        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw QuestionRejected::because('a citation title must be 1 to ' . self::MAX_TITLE . ' characters');
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $title) === 1) {
            throw QuestionRejected::because('a citation title must not contain control characters');
        }

        // The access date is when the page was read; a future date means it was not read yet.
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->accessedAt);

        if ($date === false || $date->format('Y-m-d') !== $this->accessedAt) {
            throw QuestionRejected::because('the access date must be a real YYYY-MM-DD date');
        }

        if ($date > new \DateTimeImmutable('today', new \DateTimeZone('UTC'))) {
            throw QuestionRejected::because('the access date cannot be in the future');
        }
    }
}
