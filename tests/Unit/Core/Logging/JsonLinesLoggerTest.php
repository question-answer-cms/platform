<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Logging;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Logging\JsonLinesLogger;
use QuestionAnswer\Core\Logging\RequestId;

#[CoversClass(JsonLinesLogger::class)]
final class JsonLinesLoggerTest extends TestCase
{
    private string $directory = '';

    private string $path = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-logs-' . bin2hex(random_bytes(8));
        $this->path = $this->directory . '/app.log';
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($this->directory);
    }

    private function logger(?RequestId $id = null): JsonLinesLogger
    {
        return new JsonLinesLogger($this->path, $id ?? RequestId::generate());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        $contents = file_get_contents($this->path);

        self::assertIsString($contents);

        $entries = [];

        foreach (explode("\n", trim($contents)) as $line) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $entries[] = $decoded;
        }

        return $entries;
    }

    public function testItWritesOneJsonLinePerEntry(): void
    {
        $logger = $this->logger();
        $logger->info('first');
        $logger->info('second');

        self::assertCount(2, $this->lines());
        self::assertStringEndsWith("\n", (string) file_get_contents($this->path));
    }

    public function testTheEntryCarriesTheStandardFields(): void
    {
        $this->logger()->info('Booted');

        $entry = $this->lines()[0];

        self::assertSame('info', $entry['level']);
        self::assertSame('Booted', $entry['message']);
        self::assertArrayHasKey('time', $entry);
        self::assertArrayHasKey('context', $entry);
        self::assertArrayHasKey('request_id', $entry);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/',
            (string) $entry['time']
        );
    }

    public function testEveryEntryCarriesTheSameRequestId(): void
    {
        $id = RequestId::generate();
        $logger = $this->logger($id);

        $logger->info('one');
        $logger->error('two');
        $logger->debug('three');

        foreach ($this->lines() as $entry) {
            self::assertSame($id->value, $entry['request_id']);
        }
    }

    public function testWithRequestIdReturnsANewLoggerAndLeavesTheOldOneAlone(): void
    {
        $first = RequestId::generate();
        $second = RequestId::generate();

        $logger = $this->logger($first);
        $rebound = $logger->withRequestId($second);

        $rebound->info('after rebind');
        $logger->info('original');

        $entries = $this->lines();

        self::assertSame($second->value, $entries[0]['request_id'], 'the rebind wrote with the new ID');
        self::assertSame($first->value, $entries[1]['request_id'], 'the original logger kept its own ID');
    }

    public function testContextIsWrittenAsStructuredData(): void
    {
        $this->logger()->error('Query failed', ['sql' => 'select 1', 'ms' => 12.5]);

        $entry = $this->lines()[0];

        self::assertSame('select 1', $entry['context']['sql'] ?? null);
        self::assertSame(12.5, $entry['context']['ms'] ?? null);
    }

    public function testAnEmptyContextIsAnObjectRatherThanAnArray(): void
    {
        $this->logger()->info('no context');

        $raw = (string) file_get_contents($this->path);

        self::assertStringContainsString('"context":{}', $raw, 'every line must have the same shape');
    }

    public function testEveryPsr3LevelIsAccepted(): void
    {
        $logger = $this->logger();

        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            $logger->log($level, 'message');
        }

        $levels = array_map(static fn (array $entry): string => (string) $entry['level'], $this->lines());

        self::assertSame(['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'], $levels);
    }

    public function testAnUnknownLevelIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->logger()->log('warn', 'typo');
    }

    public function testTheLevelIsNormalisedToLowerCase(): void
    {
        $this->logger()->log('WARNING', 'shouty');

        self::assertSame('warning', $this->lines()[0]['level']);
    }

    public function testAMessageWithANewlineStaysOnOneLine(): void
    {
        $this->logger()->info("first line\nsecond line");

        self::assertCount(1, $this->lines(), 'JSON encoding must keep the message on one physical line');
        self::assertSame("first line\nsecond line", $this->lines()[0]['message']);
    }

    public function testTheDirectoryIsCreated(): void
    {
        $nested = $this->directory . '/logs/nested';

        (new JsonLinesLogger($nested . '/app.log', RequestId::generate()))->info('created');

        self::assertFileExists($nested . '/app.log');
    }

    public function testAContextThatCannotBeEncodedIsDroppedRatherThanCorruptingTheFile(): void
    {
        $logger = $this->logger();

        $logger->info('valid');
        $logger->info('invalid', ['bytes' => "\xB1\x31"]);
        $logger->info('valid again');

        $entries = $this->lines();

        self::assertCount(2, $entries, 'the unserialisable entry is dropped, not half-written');
        self::assertSame('valid', $entries[0]['message']);
        self::assertSame('valid again', $entries[1]['message']);
    }

    public function testItExposesItsPathAndRequestId(): void
    {
        $id = RequestId::generate();
        $logger = $this->logger($id);

        self::assertSame($this->path, $logger->path());
        self::assertSame($id, $logger->requestId());
    }
}
