<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Template;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use RuntimeException;

#[CoversClass(CompiledTemplateEngine::class)]
final class CompiledTemplateEngineTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-templates-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/web/question', 0700, true);
    }

    protected function tearDown(): void
    {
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

    private function engine(): CompiledTemplateEngine
    {
        return new CompiledTemplateEngine(new ContextualEscaper(), $this->directory);
    }

    private function writeTemplate(string $relative, string $source): void
    {
        file_put_contents($this->directory . '/' . $relative, $source);
    }

    public function testRendersACompiledTemplateWithTheEscaperBound(): void
    {
        $this->writeTemplate('web/question/show.php', '<h1><?= $e->html($title) ?></h1><div><?= $slot->toString() ?></div>');

        $output = $this->engine()->render('web::question/show', [
            'title' => '<script>alert(1)</script>',
            'slot' => SafeHtml::fromSanitized('<em>trusted</em>'),
        ]);

        self::assertStringContainsString('&lt;script&gt;', $output, 'the title is escaped');
        self::assertStringNotContainsString('<script>alert(1)', $output);
        self::assertStringContainsString('<em>trusted</em>', $output, 'a SafeHtml value renders as markup');
    }

    public function testAnUnknownTemplateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown template');

        $this->engine()->render('web::missing/page');
    }

    public function testATemplateNameCannotEscapeTheCompiledDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->engine()->render('../etc/passwd');
    }

    public function testATemplateNameWithADisallowedCharacterIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->engine()->render('web::question/show;rm');
    }

    public function testAnEmptySlotRendersEmptySafeHtml(): void
    {
        $slot = $this->engine()->renderSlot('question.after-answer');

        self::assertSame('', $slot->toString());
    }

    public function testACrashingTemplatePropagatesAndLeavesNoBufferOpen(): void
    {
        $this->writeTemplate('web/question/boom.php', '<?php throw new RuntimeException("boom"); ?>');

        $levelBefore = ob_get_level();

        try {
            $this->engine()->render('web::question/boom');
            self::fail('the exception must propagate');
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
            self::assertSame($levelBefore, ob_get_level(), 'the output buffer is cleaned up');
        }
    }
}
