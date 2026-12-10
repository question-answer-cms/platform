<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use RuntimeException;

/**
 * A request refused before it reached the application.
 *
 * Carries the status the emitter should answer with, so the kernel can turn a
 * rejection into a response without a lookup table: 400 for a malformed or untrusted
 * request, 413 for an oversized body, 414 for an over-long URI and 431 for too many
 * header fields.
 */
final class HttpRequestRejected extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }
}
