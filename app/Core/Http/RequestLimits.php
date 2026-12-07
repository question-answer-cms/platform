<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use InvalidArgumentException;

/**
 * The ceilings applied before a request is parsed.
 *
 * Every value exists to bound work that would otherwise be attacker-controlled: the
 * header count bounds the parse loop, the URI length bounds the percent-decoding and
 * route matching, and the body size bounds how much is read before a decision is made.
 */
final readonly class RequestLimits
{
    public function __construct(
        public int $maxHeaders = 100,
        public int $maxUriLength = 2048,
        public int $maxBodyBytes = 1048576,
    ) {
        foreach (['maxHeaders' => $this->maxHeaders, 'maxUriLength' => $this->maxUriLength, 'maxBodyBytes' => $this->maxBodyBytes] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException(sprintf('Request limit "%s" must be positive.', $name));
            }
        }
    }
}
