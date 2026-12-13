<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Fixtures;

use Generator;

/**
 * Synthetic content nodes for benchmarks and tests: deterministic, obviously fake, bounded.
 *
 * Two properties matter and are both tested:
 *
 * - **Same seed, same data.** Every value comes from the seeded PRNG, never from `random_int`,
 *   time or the filesystem, so a benchmark can be compared against an identical corpus.
 * - **Obviously synthetic.** Ids are sequential, the vocabulary is invented and every stored
 *   value carries the word "synthetic" — a fixture that could be mistaken for real content is
 *   a data-protection problem the moment someone copies a database.
 *
 * The generator yields nodes one at a time, so a 100k dataset never exists as one array.
 * Thread shape: every fourth node is a question, the rest are answers to the most recent
 * question, which respects the depth-1 invariant without needing the application's rules.
 */
final class ContentNodeFixtureGenerator
{
    /**
     * The dataset sizes the benchmarks use.
     *
     * @var array<string, int>
     */
    public const DATASETS = [
        'empty' => 0,
        '1k' => 1000,
        '10k' => 10000,
        '100k' => 100000,
    ];

    public const SYNTHETIC_AUTHOR_ID = 1;

    /**
     * @var non-empty-list<string>
     */
    private const VOCABULARY = [
        'synthetic', 'placeholder', 'widget', 'gizmo', 'sprocket', 'flux', 'quasar', 'nimbus',
        'lorem', 'ipsum', 'dollar', 'harbour', 'meadow', 'lantern', 'compass', 'beacon',
    ];

    public function __construct(
        private readonly string $locale = 'en',
    ) {
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function generate(int $nodes, int $seed): Generator
    {
        $random = new DeterministicRandom($seed);
        $currentQuestion = 0;

        for ($id = 1; $id <= $nodes; $id++) {
            $isQuestion = $id % 4 === 1;

            if ($isQuestion) {
                $currentQuestion = $id;
            }

            yield $id => [
                'id' => $id,
                'type' => $isQuestion ? 'question' : 'answer',
                'parent_id' => $isQuestion ? null : $currentQuestion,
                'root_id' => $currentQuestion,
                'depth' => $isQuestion ? 0 : 1,
                'author_id' => self::SYNTHETIC_AUTHOR_ID,
                'status' => 'published',
                'visibility' => 'public',
                'locale' => $this->locale,
                'translation_group_id' => null,
                'current_revision_id' => null,
                'body_text' => $random->phrase(self::VOCABULARY, 5),
                // DATETIME(6), not RFC 3339: MySQL rejects the "T"/"Z" form under strict mode.
                'published_at' => sprintf('2026-01-01 %02d:%02d:00', $random->below(24), $random->below(60)),
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
                'deleted_at' => null,
            ];
        }
    }

    /**
     * The rows a fixture assumes already exist: one synthetic author.
     *
     * @return array<string, mixed>
     */
    public function author(): array
    {
        return [
            'id' => self::SYNTHETIC_AUTHOR_ID,
            'email' => 'fixture-author@example.com',
            'display_name' => 'Synthetic Author',
            'password_hash' => null,
            'status' => 'active',
            'locale' => $this->locale,
            'mfa_required' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
    }
}
