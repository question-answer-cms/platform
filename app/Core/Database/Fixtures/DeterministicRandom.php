<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Fixtures;

/**
 * A small deterministic PRNG, seeded explicitly.
 *
 * `mt_rand()` after `mt_srand()` would work, but it is process-global: a fixture generator
 * that reseeds shared state can be perturbed by any other code that calls it, and two
 * generators running in one process would interfere. This is local state, so "same seed,
 * same dataset" holds regardless of what else is running.
 *
 * Park–Miller's minimal standard LCG is used rather than xorshift because every intermediate
 * value stays inside a 64-bit integer: `state * 48271` peaks near 1.0e14, far below
 * `PHP_INT_MAX`, so there is no float promotion and the sequence is identical on every
 * platform. The first attempt used a 64-bit xorshift with a `0xFFFFFFFFFFFFFFFF` mask, which
 * overflows to float in PHP and produced warnings and a degenerate sequence — a reminder that
 * "deterministic" needs arithmetic that is actually exact.
 */
final class DeterministicRandom
{
    private const MODULUS = 2147483647;

    private const MULTIPLIER = 48271;

    private int $state;

    public function __construct(int $seed)
    {
        $normalised = abs($seed) % self::MODULUS;

        // Zero is a fixed point for a multiplicative generator.
        $this->state = $normalised === 0 ? 1 : $normalised;
    }

    public function next(): int
    {
        $this->state = ($this->state * self::MULTIPLIER) % self::MODULUS;

        return $this->state;
    }

    /**
     * A value in [0, $bound).
     */
    public function below(int $bound): int
    {
        if ($bound <= 1) {
            return 0;
        }

        return $this->next() % $bound;
    }

    /**
     * Pick one element of a non-empty list.
     *
     * @template T
     *
     * @param non-empty-list<T> $values
     *
     * @return T
     */
    public function pick(array $values): mixed
    {
        return $values[$this->below(count($values))];
    }

    /**
     * A short synthetic phrase. The vocabulary is deliberately invented so a fixture can
     * never be mistaken for real content.
     *
     * @param non-empty-list<string> $vocabulary
     */
    public function phrase(array $vocabulary, int $words): string
    {
        $parts = [];

        for ($i = 0; $i < $words; $i++) {
            $parts[] = $this->pick($vocabulary);
        }

        return implode(' ', $parts);
    }
}
