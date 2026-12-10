<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Logging;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Logging\RequestId;

#[CoversClass(RequestId::class)]
final class RequestIdTest extends TestCase
{
    public function testAGeneratedIdIsRandomHex(): void
    {
        $id = RequestId::generate();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id->value);
        self::assertSame($id->value, (string) $id);
    }

    public function testGeneratedIdsDiffer(): void
    {
        self::assertNotSame(RequestId::generate()->value, RequestId::generate()->value);
    }

    public function testAUuidIsAdoptedFromTheHeader(): void
    {
        $uuid = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';

        self::assertSame($uuid, RequestId::fromHeader($uuid)?->value);
    }

    public function testABoundedTracingHeaderIsAdopted(): void
    {
        self::assertSame('abc12345', RequestId::fromHeader('abc12345')?->value);
    }

    public function testWhitespaceAroundAValidHeaderIsTrimmed(): void
    {
        self::assertSame('abc12345', RequestId::fromHeader('  abc12345  ')?->value);
    }

    public function testAnAbsentHeaderYieldsNothing(): void
    {
        self::assertNull(RequestId::fromHeader(null));
    }

    public function testAnEmptyHeaderYieldsNothing(): void
    {
        self::assertNull(RequestId::fromHeader(''));
    }

    public function testATooShortHeaderIsRejected(): void
    {
        self::assertNull(RequestId::fromHeader('abc1234'));
    }

    public function testATooLongHeaderIsRejected(): void
    {
        self::assertNull(RequestId::fromHeader(str_repeat('a', 65)));
    }

    public function testANewlineIsRejectedBecauseItWouldInjectALogLine(): void
    {
        self::assertNull(RequestId::fromHeader("abc12345\nEVIL"));
    }

    public function testAControlCharacterIsRejected(): void
    {
        self::assertNull(RequestId::fromHeader("abc12345\x07"));
    }

    public function testASpaceInsideTheValueIsRejected(): void
    {
        self::assertNull(RequestId::fromHeader('abc 12345'));
    }

    public function testAPathLikeValueIsRejected(): void
    {
        self::assertNull(RequestId::fromHeader('../../etc/passwd'));
    }

    public function testAValidHeaderIsAdoptedOrAFreshIdIsGenerated(): void
    {
        self::assertSame('abc12345', RequestId::fromHeaderOrGenerate('abc12345')->value);

        $generated = RequestId::fromHeaderOrGenerate("bad\nheader");

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $generated->value);
    }
}
