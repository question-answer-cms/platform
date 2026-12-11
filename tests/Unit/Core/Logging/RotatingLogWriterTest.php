<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Logging;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Logging\AppendLogWriter;
use QuestionAnswer\Core\Logging\JsonLinesLogger;
use QuestionAnswer\Core\Logging\RequestId;
use QuestionAnswer\Core\Logging\RotatingLogWriter;

#[CoversClass(RotatingLogWriter::class)]
#[CoversClass(AppendLogWriter::class)]
#[CoversClass(JsonLinesLogger::class)]
final class RotatingLogWriterTest extends TestCase
{
    private string $directory = '';

    private string $path = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-rotate-' . bin2hex(random_bytes(8));
        $this->path = $this->directory . '/app.log';
        mkdir($this->directory, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    /**
     * @return list<string>
     */
    private function logFiles(): array
    {
        $files = glob($this->directory . '/*.log') ?: [];
        sort($files);

        return $files;
    }

    private function totalLines(): int
    {
        $lines = 0;

        foreach ($this->logFiles() as $file) {
            $contents = (string) file_get_contents($file);
            $lines += $contents === '' ? 0 : substr_count($contents, "\n");
        }

        return $lines;
    }

    public function testItAppendsWithoutRotatingUnderTheLimit(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 10_000);

        $writer->write("one\n");
        $writer->write("two\n");

        self::assertCount(1, $this->logFiles());
        self::assertSame("one\ntwo\n", (string) file_get_contents($this->path));
    }

    public function testTheDirectoryIsCreated(): void
    {
        (new RotatingLogWriter($this->directory . '/nested/logs/app.log'))->write("line\n");

        self::assertFileExists($this->directory . '/nested/logs/app.log');
    }

    public function testItRotatesWhenTheSizeWouldBeExceeded(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 120);

        for ($i = 0; $i < 6; $i++) {
            $writer->write(str_repeat('x', 50) . "\n");
        }

        self::assertGreaterThan(1, count($this->logFiles()), 'the file must have been rotated');
        self::assertSame(6, $this->totalLines(), 'rotation must not lose a line');
    }

    public function testItRotatesWhenTheDayChanges(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 1_000_000);

        $writer->write("yesterday\n");

        // Pretend the current file was last written yesterday.
        touch($this->path, time() - 86400);

        $writer->write("today\n");

        self::assertCount(2, $this->logFiles(), 'a date change rotates even when the file is small');
        self::assertSame(2, $this->totalLines());
    }

    public function testRotationTargetsAreUnique(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 10);

        $writer->write("first line that is long enough\n");
        $writer->write("second line that is long enough\n");
        $writer->write("third line that is long enough\n");

        $live = $this->path;
        $archives = array_values(array_filter($this->logFiles(), static fn (string $f): bool => $f !== $live));

        self::assertGreaterThanOrEqual(2, count($archives));
        self::assertCount(count($archives), array_unique($archives), 'two rotations must not collide on one name');
    }

    public function testRetentionDeletesArchivesOlderThanTheWindow(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 1_000_000, retentionDays: 7);

        $writer->write("current\n");

        $old = $this->directory . '/app-20200101-000000-aaaaaa.log';
        $recent = $this->directory . '/app-' . gmdate('Ymd-His') . '-bbbbbb.log';
        file_put_contents($old, "old\n");
        file_put_contents($recent, "recent\n");
        touch($old, time() - (30 * 86400));

        $removed = $writer->prune();

        self::assertSame(1, $removed);
        self::assertFileDoesNotExist($old);
        self::assertFileExists($recent);
        self::assertFileExists($this->path, 'the live log is never pruned');
    }

    public function testRetentionKeepsTheLiveLogEvenWhenItsMtimeIsOld(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 1_000_000, retentionDays: 7);

        $writer->write("line\n");
        touch($this->path, time() - (30 * 86400));

        self::assertSame(0, $writer->prune());
        self::assertFileExists($this->path);
    }

    public function testPruningIsBoundedPerCall(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 1_000_000, retentionDays: 1);

        for ($i = 0; $i < RotatingLogWriter::PRUNE_BATCH + 20; $i++) {
            $file = $this->directory . '/app-old-' . $i . '.log';
            file_put_contents($file, "old\n");
            touch($file, time() - (10 * 86400));
        }

        $removed = $writer->prune();

        self::assertSame(RotatingLogWriter::PRUNE_BATCH, $removed, 'one call must not scan an unbounded directory');
    }

    public function testTwoWritersLoseNoLines(): void
    {
        $first = new RotatingLogWriter($this->path, maxBytes: 400);
        $second = new RotatingLogWriter($this->path, maxBytes: 400);

        for ($i = 0; $i < 50; $i++) {
            $first->write('first ' . str_repeat('a', 30) . "\n");
            $second->write('second ' . str_repeat('b', 30) . "\n");
        }

        self::assertSame(
            100,
            $this->totalLines(),
            'a rotation raced by two writers must not lose or duplicate a line'
        );
    }

    public function testASizeOfZeroIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RotatingLogWriter($this->path, maxBytes: 0);
    }

    public function testARetentionWindowBelowOneDayIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RotatingLogWriter($this->path, retentionDays: 0);
    }

    public function testTheLoggerWritesThroughTheRotatingWriter(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 300);
        $logger = new JsonLinesLogger($this->path, RequestId::generate(), null, 'app', $writer);

        for ($i = 0; $i < 8; $i++) {
            $logger->info('entry ' . $i);
        }

        self::assertGreaterThan(1, count($this->logFiles()));

        $entries = 0;

        foreach ($this->logFiles() as $file) {
            foreach (explode("\n", trim((string) file_get_contents($file))) as $line) {
                if ($line === '') {
                    continue;
                }

                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('app', $decoded['channel']);
                self::assertArrayHasKey('request_id', $decoded);
                $entries++;
            }
        }

        self::assertSame(8, $entries);
    }

    public function testTheAppendWriterIsTheDefault(): void
    {
        $logger = new JsonLinesLogger($this->path, RequestId::generate());
        $logger->info('default writer');

        self::assertFileExists($this->path);
        self::assertStringContainsString('default writer', (string) file_get_contents($this->path));
    }

    public function testWithChannelKeepsTheWriter(): void
    {
        $writer = new RotatingLogWriter($this->path, maxBytes: 10_000);
        $logger = new JsonLinesLogger($this->path, RequestId::generate(), null, 'app', $writer);

        $security = $logger->withChannel('security');
        $security->warning('still rotating');

        self::assertStringContainsString('"channel":"security"', (string) file_get_contents($this->path));
    }
}
