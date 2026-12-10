<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Compiler;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Compiler\ArtifactWriter;

#[CoversClass(ArtifactWriter::class)]
final class ArtifactWriterTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-artifacts-' . bin2hex(random_bytes(8));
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

    public function testItWritesAndReadsAnArtifact(): void
    {
        $writer = new ArtifactWriter($this->directory);

        $path = $writer->write('routes.php', "<?php\nreturn [];\n");

        self::assertSame($writer->path('routes.php'), $path);
        self::assertSame("<?php\nreturn [];\n", $writer->read('routes.php'));
        self::assertTrue($writer->exists('routes.php'));
    }

    public function testItCreatesTheDirectoryItNeeds(): void
    {
        $writer = new ArtifactWriter($this->directory . '/nested/deeper');

        $writer->write('manifest.php', "<?php\nreturn [];\n");

        self::assertFileExists($this->directory . '/nested/deeper/manifest.php');
    }

    public function testAnOverwriteReplacesTheWholeFile(): void
    {
        $writer = new ArtifactWriter($this->directory);

        $writer->write('config.php', "<?php\nreturn ['long' => 'value', 'another' => 'value'];\n");
        $writer->write('config.php', "<?php\nreturn [];\n");

        self::assertSame("<?php\nreturn [];\n", $writer->read('config.php'));
    }

    public function testNoTemporaryFileIsLeftBehind(): void
    {
        $writer = new ArtifactWriter($this->directory);
        $writer->write('routes.php', "<?php\nreturn [];\n");

        $files = array_values(array_diff(scandir($this->directory) ?: [], ['.', '..']));

        self::assertSame(['routes.php'], $files, 'the rename must leave exactly the artifact');
    }

    public function testAPathSeparatorInTheNameIsRefused(): void
    {
        $writer = new ArtifactWriter($this->directory);

        $this->expectException(InvalidArgumentException::class);

        $writer->path('../outside.php');
    }

    public function testAnAbsolutePathInTheNameIsRefused(): void
    {
        $writer = new ArtifactWriter($this->directory);

        $this->expectException(InvalidArgumentException::class);

        $writer->path('/etc/passwd.php');
    }

    public function testANonPhpNameIsRefused(): void
    {
        $writer = new ArtifactWriter($this->directory);

        $this->expectException(InvalidArgumentException::class);

        $writer->path('routes');
    }

    public function testReadingAMissingArtifactReturnsNull(): void
    {
        self::assertNull((new ArtifactWriter($this->directory))->read('absent.php'));
        self::assertFalse((new ArtifactWriter($this->directory))->exists('absent.php'));
    }
}
