<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Http\AddressGuard;
use QuestionAnswer\Core\Http\UnsafeDestination;

#[CoversClass(AddressGuard::class)]
#[CoversClass(UnsafeDestination::class)]
final class AddressGuardTest extends TestCase
{
    private AddressGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new AddressGuard();
    }

    public function testPublicAddressesAreAllowed(): void
    {
        foreach (['93.184.216.34', '1.1.1.1', '2606:4700:4700::1111'] as $address) {
            self::assertTrue($this->guard->isPublic($address), $address);
        }
    }

    public function testLoopbackIsRefused(): void
    {
        self::assertFalse($this->guard->isPublic('127.0.0.1'));
        self::assertFalse($this->guard->isPublic('127.255.255.254'));
        self::assertFalse($this->guard->isPublic('::1'));
    }

    public function testPrivateRangesAreRefused(): void
    {
        foreach (['10.0.0.1', '172.16.0.1', '172.31.255.254', '192.168.1.1'] as $address) {
            self::assertFalse($this->guard->isPublic($address), $address);
        }
    }

    public function testLinkLocalAndMetadataAddressesAreRefused(): void
    {
        self::assertFalse($this->guard->isPublic('169.254.169.254'), 'the cloud metadata address');
        self::assertFalse($this->guard->isPublic('169.254.0.1'));
        self::assertFalse($this->guard->isPublic('fe80::1'));
    }

    public function testCgnatIsRefused(): void
    {
        self::assertFalse($this->guard->isPublic('100.64.0.1'));
        self::assertFalse($this->guard->isPublic('100.127.255.254'));
    }

    public function testMulticastAndUnspecifiedAreRefused(): void
    {
        self::assertFalse($this->guard->isPublic('224.0.0.1'));
        self::assertFalse($this->guard->isPublic('239.255.255.250'));
        self::assertFalse($this->guard->isPublic('0.0.0.0'));
        self::assertFalse($this->guard->isPublic('::'));
        self::assertFalse($this->guard->isPublic('ff02::1'));
    }

    public function testReservedAndBenchmarkRangesAreRefused(): void
    {
        self::assertFalse($this->guard->isPublic('240.0.0.1'));
        self::assertFalse($this->guard->isPublic('198.18.0.1'));
    }

    public function testUniqueLocalIpv6IsRefused(): void
    {
        self::assertFalse($this->guard->isPublic('fc00::1'));
        self::assertFalse($this->guard->isPublic('fd12:3456::1'));
    }

    public function testAnIpv4MappedMetadataAddressIsRefused(): void
    {
        self::assertFalse(
            $this->guard->isPublic('::ffff:169.254.169.254'),
            'the mapped form is the one a naive IPv6 check lets through'
        );
        self::assertFalse($this->guard->isPublic('::ffff:127.0.0.1'));
        self::assertFalse($this->guard->isPublic('::ffff:10.0.0.1'));
    }

    public function testAnIpv4MappedPublicAddressIsAllowed(): void
    {
        self::assertTrue($this->guard->isPublic('::ffff:1.1.1.1'));
    }

    public function testANonAddressIsRefused(): void
    {
        self::assertFalse($this->guard->isPublic('example.com'));
        self::assertFalse($this->guard->isPublic(''));
    }

    public function testAssertPublicThrowsForARefusedAddress(): void
    {
        $this->expectException(UnsafeDestination::class);

        $this->guard->assertPublic('169.254.169.254', 'metadata.internal');
    }

    public function testAssertPublicAcceptsAPublicAddress(): void
    {
        $this->guard->assertPublic('1.1.1.1', 'one.one.one.one');

        self::expectNotToPerformAssertions();
    }
}
