<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Logging;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Logging\ChannelLoggerFactory;
use QuestionAnswer\Core\Logging\JsonLinesLogger;
use QuestionAnswer\Core\Logging\RequestId;
use QuestionAnswer\Core\Logging\SecretRedactor;

#[CoversClass(ChannelLoggerFactory::class)]
#[CoversClass(JsonLinesLogger::class)]
final class ChannelLoggerFactoryTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-channels-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/*') ?: [] as $path) {
            @unlink($path);
        }

        @rmdir($this->directory);
    }

    private function factory(?SecretRedactor $redactor = null): ChannelLoggerFactory
    {
        return new ChannelLoggerFactory(
            $this->directory,
            $redactor ?? new SecretRedactor(),
            RequestId::generate(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(string $channel): array
    {
        $path = $this->directory . '/' . $channel . '.log';

        if (!is_file($path)) {
            return [];
        }

        $contents = (string) file_get_contents($path);
        $entries = [];

        foreach (explode("\n", trim($contents)) as $line) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $entries[] = $decoded;
        }

        return $entries;
    }

    private function rawContents(string $channel): string
    {
        $path = $this->directory . '/' . $channel . '.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    public function testTheFourDeclaredChannelsExist(): void
    {
        self::assertSame(['app', 'security', 'audit', 'mail'], ChannelLoggerFactory::CHANNELS);
    }

    public function testEachChannelWritesItsOwnFile(): void
    {
        $factory = $this->factory();

        $factory->channel('app')->info('booted');
        $factory->channel('security')->warning('login failed');
        $factory->channel('audit')->log('notice', 'content published');
        $factory->channel('mail')->error('smtp refused');

        self::assertSame('booted', $this->entries('app')[0]['message'] ?? null);
        self::assertSame('login failed', $this->entries('security')[0]['message'] ?? null);
        self::assertSame('content published', $this->entries('audit')[0]['message'] ?? null);
        self::assertSame('smtp refused', $this->entries('mail')[0]['message'] ?? null);
    }

    public function testEachEntryCarriesItsChannel(): void
    {
        $factory = $this->factory();
        $factory->channel('security')->info('entry');

        self::assertSame('security', $this->entries('security')[0]['channel'] ?? null);
    }

    public function testAllChannelsShareOneRequestId(): void
    {
        $factory = $this->factory();

        foreach ($factory->all() as $logger) {
            $logger->info('same request');
        }

        $ids = [];

        foreach (ChannelLoggerFactory::CHANNELS as $channel) {
            $ids[] = $this->entries($channel)[0]['request_id'] ?? null;
        }

        self::assertCount(1, array_unique($ids), 'correlation must span channels, not stop at one file');
    }

    public function testAnUnknownChannelIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->factory()->channel('../../etc/passwd');
    }

    public function testASeededSecretNeverReachesAnyLogFile(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('sup3r-s3cret-token');

        $factory = $this->factory($redactor);

        foreach ($factory->all() as $logger) {
            $logger->error('failure with sup3r-s3cret-token', [
                'db' => ['password' => 'sup3r-s3cret-token'],
                'url' => 'mysql://user:sup3r-s3cret-token@db/internal',
                'note' => 'token sup3r-s3cret-token',
            ]);
        }

        foreach (ChannelLoggerFactory::CHANNELS as $channel) {
            self::assertStringNotContainsString('sup3r-s3cret-token', $this->rawContents($channel), $channel . ' leaked the secret');
        }
    }

    public function testASensitiveKeyNeverReachesAFileEvenWhenUnregistered(): void
    {
        $factory = $this->factory();

        $factory->channel('app')->error('login', ['password' => 'unregistered-value']);

        self::assertStringNotContainsString('unregistered-value', $this->rawContents('app'));
    }

    public function testTheRedactorIsSharedAcrossChannels(): void
    {
        $redactor = new SecretRedactor();
        $factory = $this->factory($redactor);

        $redactor->registerSecret('registered-later');

        $factory->channel('mail')->info('sending with registered-later');

        self::assertStringNotContainsString('registered-later', $this->rawContents('mail'));
    }

    public function testWithRequestIdRebindsEveryChannel(): void
    {
        $factory = $this->factory();
        $fixed = RequestId::fromHeader('fixedrequestid1');

        self::assertNotNull($fixed);

        $rebound = $factory->withRequestId($fixed);
        $rebound->channel('app')->info('after rebind');

        self::assertSame('fixedrequestid1', $this->entries('app')[0]['request_id'] ?? null);
    }

    public function testACustomChannelSetIsHonoured(): void
    {
        $factory = new ChannelLoggerFactory(
            $this->directory,
            new SecretRedactor(),
            RequestId::generate(),
            ['app', 'security'],
        );

        self::assertSame(['app', 'security'], array_keys($factory->all()));

        $this->expectException(InvalidArgumentException::class);
        $factory->channel('audit');
    }
}
