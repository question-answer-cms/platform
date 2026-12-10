<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Cache\CacheKey;

#[CoversClass(CacheKey::class)]
final class CacheKeyTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function dimensions(): array
    {
        return ['locale' => 'en', 'theme' => 'default', 'visibility' => 'public'];
    }

    public function testAKeyIsNamespaceAndDimensions(): void
    {
        self::assertSame(
            'question:locale=en:theme=default:visibility=public',
            CacheKey::build('question', $this->dimensions())
        );
    }

    public function testTheSameDimensionsProduceTheSameKeyWhateverTheOrder(): void
    {
        $first = CacheKey::build('question', ['locale' => 'en', 'theme' => 'default', 'visibility' => 'public']);
        $second = CacheKey::build('question', ['visibility' => 'public', 'locale' => 'en', 'theme' => 'default']);

        self::assertSame($first, $second);
    }

    public function testADifferentLocaleProducesADifferentKey(): void
    {
        self::assertNotSame(
            CacheKey::build('question', $this->dimensions()),
            CacheKey::build('question', ['locale' => 'de', 'theme' => 'default', 'visibility' => 'public'])
        );
    }

    public function testADifferentVisibilityProducesADifferentKey(): void
    {
        self::assertNotSame(
            CacheKey::build('question', $this->dimensions()),
            CacheKey::build('question', ['locale' => 'en', 'theme' => 'default', 'visibility' => 'private'])
        );
    }

    public function testAMissingRequiredDimensionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::build('question', ['locale' => 'en', 'theme' => 'default']);
    }

    public function testAnEmptyRequiredDimensionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::build('question', ['locale' => '', 'theme' => 'default', 'visibility' => 'public']);
    }

    public function testTheRepresentationDimensionIsOptionalButHonoured(): void
    {
        $without = CacheKey::build('question', $this->dimensions());
        $with = CacheKey::build('question', $this->dimensions() + ['representation' => 'markdown']);

        self::assertStringContainsString('representation=markdown', $with);
        self::assertNotSame($without, $with);
    }

    public function testAnEmptyNamespaceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::build('', $this->dimensions());
    }

    public function testAValueOutsideTheAllowedCharactersIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::build('question', ['locale' => 'en us', 'theme' => 'default', 'visibility' => 'public']);
    }

    public function testAPathTraversalValueIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::build('question', ['locale' => '../etc', 'theme' => 'default', 'visibility' => 'public']);
    }

    public function testAnOverlongKeyIsHashedRatherThanTruncated(): void
    {
        $long = str_repeat('a', 180);
        $key = CacheKey::build($long, ['locale' => 'en', 'theme' => 'default', 'visibility' => 'public']);

        self::assertLessThanOrEqual(CacheKey::MAX_LENGTH, strlen($key));
        self::assertStringContainsString(':h:', $key);
        self::assertStringStartsWith('ns-', $key, 'an over-long namespace is digested too, or the key stays too long');
        self::assertTrue(CacheKey::isValid($key), 'the hashed key must itself satisfy the rules');
    }

    public function testTheHashedKeyIsDeterministicAndDistinct(): void
    {
        $namespace = str_repeat('n', 190);

        $first = CacheKey::build($namespace, ['locale' => 'en', 'theme' => 'default', 'visibility' => 'public']);
        $again = CacheKey::build($namespace, ['locale' => 'en', 'theme' => 'default', 'visibility' => 'public']);
        $other = CacheKey::build($namespace, ['locale' => 'de', 'theme' => 'default', 'visibility' => 'public']);

        self::assertSame($first, $again);
        self::assertNotSame($first, $other, 'a hash collision would serve the wrong audience the right page');
    }

    public function testAKeyWithNoDimensionsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::build('question', []);
    }

    public function testValidityFollowsTheDocumentedRules(): void
    {
        self::assertTrue(CacheKey::isValid('question:locale=en'));
        self::assertFalse(CacheKey::isValid(''));
        self::assertFalse(CacheKey::isValid('question with space'));
        self::assertFalse(CacheKey::isValid(str_repeat('a', CacheKey::MAX_LENGTH + 1)));
    }

    public function testAssertValidRejectsAnInvalidKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CacheKey::assertValid('question:locale=en/../../etc');
    }
}
