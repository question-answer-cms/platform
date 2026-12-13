<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Database\Fixtures\ContentNodeFixtureGenerator;
use QuestionAnswer\Core\Database\Fixtures\DeterministicRandom;

#[CoversClass(ContentNodeFixtureGenerator::class)]
#[CoversClass(DeterministicRandom::class)]
final class ContentNodeFixtureGeneratorTest extends TestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private function collect(ContentNodeFixtureGenerator $generator, int $nodes, int $seed): array
    {
        $rows = [];

        foreach ($generator->generate($nodes, $seed) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function testTheSameSeedProducesIdenticalData(): void
    {
        $generator = new ContentNodeFixtureGenerator();

        self::assertSame(
            $this->collect($generator, 200, 4242),
            $this->collect($generator, 200, 4242),
            'a benchmark compared against "the same" data must actually get the same data'
        );
    }

    public function testADifferentSeedProducesDifferentContent(): void
    {
        $generator = new ContentNodeFixtureGenerator();

        $first = array_column($this->collect($generator, 50, 1), 'body_text');
        $second = array_column($this->collect($generator, 50, 2), 'body_text');

        self::assertNotSame($first, $second);
    }

    public function testTheGeneratorIsIndependentOfGlobalRandomState(): void
    {
        $generator = new ContentNodeFixtureGenerator();
        $expected = $this->collect($generator, 20, 99);

        // Perturbing the global generator must not change a seeded fixture.
        mt_srand(12345);
        mt_rand();

        self::assertSame($expected, $this->collect($generator, 20, 99));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function datasetSizes(): iterable
    {
        foreach (ContentNodeFixtureGenerator::DATASETS as $name => $size) {
            yield $name => [$size];
        }
    }

    #[DataProvider('datasetSizes')]
    public function testADatasetYieldsExactlyItsSize(int $size): void
    {
        $count = 0;

        foreach ((new ContentNodeFixtureGenerator())->generate($size, 7) as $index => $row) {
            $count++;

            // Per-row assertions on the 100k set would add 200k assertions to CI for no extra
            // coverage; the shape is proven on the smaller sets and the count is what matters here.
            if ($size <= 1000) {
                self::assertSame($count, $index, 'ids are sequential, which also proves determinism');
                self::assertSame($count, $row['id']);
            }
        }

        self::assertSame($size, $count);
    }

    public function testTheDatasetNamesMatchTheBenchmarkSizes(): void
    {
        self::assertSame(
            ['empty' => 0, '1k' => 1000, '10k' => 10000, '100k' => 100000],
            ContentNodeFixtureGenerator::DATASETS
        );
    }

    public function testEveryRowRespectsTheThreadShape(): void
    {
        $currentQuestion = 0;

        foreach ((new ContentNodeFixtureGenerator())->generate(100, 11) as $row) {
            if ($row['type'] === 'question') {
                $currentQuestion = $row['id'];
                self::assertSame(0, $row['depth']);
                self::assertNull($row['parent_id']);
            } else {
                self::assertSame('answer', $row['type']);
                self::assertSame(1, $row['depth']);
                self::assertSame($currentQuestion, $row['parent_id'], 'an answer points at its question');
            }

            self::assertSame($currentQuestion, $row['root_id'], 'every node names its question as the root');
        }
    }

    public function testFixturesAreObviouslySynthetic(): void
    {
        $generator = new ContentNodeFixtureGenerator();

        foreach ($generator->generate(50, 3) as $row) {
            $text = (string) $row['body_text'];

            self::assertMatchesRegularExpression('/^[a-z]+( [a-z]+){4}$/', $text);
            self::assertStringNotContainsString('@', $text, 'no accidental address in body text');
        }

        $author = $generator->author();

        self::assertSame('fixture-author@example.com', $author['email'], 'reserved example domain only');
        self::assertSame('Synthetic Author', $author['display_name']);
    }

    public function testAnEmptyDatasetYieldsNothing(): void
    {
        self::assertSame([], $this->collect(new ContentNodeFixtureGenerator(), 0, 1));
    }

    public function testThePrngNeverReturnsAZeroStateSequence(): void
    {
        $random = new DeterministicRandom(0);
        $values = [];

        for ($i = 0; $i < 5; $i++) {
            $values[] = $random->next();
        }

        self::assertCount(5, array_unique($values), 'a zero seed must not collapse the sequence');
    }

    public function testBelowStaysInRange(): void
    {
        $random = new DeterministicRandom(123);

        for ($i = 0; $i < 200; $i++) {
            $value = $random->below(7);
            self::assertGreaterThanOrEqual(0, $value);
            self::assertLessThan(7, $value);
        }
    }
}
