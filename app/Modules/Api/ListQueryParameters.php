<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Http\Request;

/**
 * Validated, bounded pagination and filter parameters for /api/v1 list endpoints (API-003).
 */
final readonly class ListQueryParameters
{
    public const DEFAULT_LIMIT = 20;
    public const MIN_LIMIT = 1;
    public const MAX_LIMIT = 100;

    /**
     * @var list<string>
     */
    public const ALLOWED_STATUSES = ['open', 'closed', 'answered'];

    public function __construct(
        public ?OpaqueCursor $cursor = null,
        public int $limit = self::DEFAULT_LIMIT,
        public ?string $topic = null,
        public ?string $status = null,
        public ?bool $answered = null,
        public ?string $locale = null,
        public ?string $since = null,
    ) {
    }

    /**
     * Parse and validate query parameters from an HTTP Request, failing closed with 400 ProblemDocument.
     *
     * @throws ApiProblemException When cursor, limit, or any filter is invalid.
     */
    public static function fromRequest(Request $request): self
    {
        $limit = self::DEFAULT_LIMIT;

        if (array_key_exists('limit', $request->query)) {
            $rawLimit = $request->query['limit'];

            if (!is_string($rawLimit) || preg_match('/^[0-9]+$/', $rawLimit) !== 1) {
                throw self::badRequest('invalid-limit', 'Parameter "limit" must be an integer between 1 and 100.', $request->path);
            }

            $parsedLimit = (int) $rawLimit;

            if ($parsedLimit < self::MIN_LIMIT || $parsedLimit > self::MAX_LIMIT) {
                throw self::badRequest('invalid-limit', 'Parameter "limit" must be between 1 and 100.', $request->path);
            }

            $limit = $parsedLimit;
        }

        $cursor = null;

        if (array_key_exists('cursor', $request->query)) {
            $rawCursor = $request->query['cursor'];

            if (!is_string($rawCursor)) {
                throw self::badRequest('invalid-cursor', 'The supplied pagination cursor is invalid.', $request->path);
            }

            $cursor = OpaqueCursor::decode($rawCursor, $request->path);
        }

        $topic = self::optionalString($request, 'topic');

        if ($topic !== null && preg_match('/^[a-z0-9-]{1,64}$/', $topic) !== 1) {
            throw self::badRequest('invalid-filter', 'Parameter "topic" must be a lowercase slug.', $request->path);
        }

        $status = self::optionalString($request, 'status');

        if ($status !== null && !in_array($status, self::ALLOWED_STATUSES, true)) {
            throw self::badRequest('invalid-filter', 'Parameter "status" must be one of: open, closed, answered.', $request->path);
        }

        $answered = null;
        $rawAnswered = self::optionalString($request, 'answered');

        if ($rawAnswered !== null) {
            $answered = match ($rawAnswered) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw self::badRequest(
                    'invalid-filter',
                    'Parameter "answered" must be a boolean (true or false).',
                    $request->path,
                ),
            };
        }

        $since = self::optionalString($request, 'since');

        if ($since !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            throw self::badRequest('invalid-filter', 'Parameter "since" must use YYYY-MM-DD format.', $request->path);
        }

        $locale = self::optionalString($request, 'locale');

        return new self(
            cursor: $cursor,
            limit: $limit,
            topic: $topic,
            status: $status,
            answered: $answered,
            locale: $locale,
            since: $since,
        );
    }

    private static function optionalString(Request $request, string $key): ?string
    {
        if (!array_key_exists($key, $request->query)) {
            return null;
        }

        $value = $request->query[$key];

        if (!is_string($value)) {
            throw self::badRequest('invalid-filter', sprintf('Parameter "%s" must be a scalar string.', $key), $request->path);
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function badRequest(string $code, string $detail, string $instance): ApiProblemException
    {
        return new ApiProblemException(
            new ProblemDocument(
                type: 'urn:question-answer:problem:' . $code,
                title: 'Bad Request',
                status: 400,
                detail: $detail,
                instance: $instance,
            ),
        );
    }
}
