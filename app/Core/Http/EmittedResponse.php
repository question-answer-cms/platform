<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

/**
 * A response flattened into exactly what the SAPI will receive.
 *
 * Separating this from emission is what makes the interesting behaviour testable: the
 * header list and the HEAD body suppression can be asserted in a unit test, while the
 * three lines that call `header()` and `echo` remain the only untested part.
 */
final readonly class EmittedResponse
{
    /**
     * @param list<array{name: string, value: string, replace: bool}> $headers `replace` is
     *                                                                             false for a repeated header name, so the emitter appends instead of overwriting
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }
}
