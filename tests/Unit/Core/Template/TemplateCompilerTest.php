<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Template;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Template\TemplateCompileError;
use QuestionAnswer\Core\Template\TemplateCompiler;

#[CoversClass(TemplateCompiler::class)]
#[CoversClass(TemplateCompileError::class)]
final class TemplateCompilerTest extends TestCase
{
    private function compiler(): TemplateCompiler
    {
        return new TemplateCompiler();
    }

    public function testAcceptsTheFourApprovedSinksInTheirContexts(): void
    {
        $source = '<p><?= $e->html($title) ?></p>'
            . '<a href="<?= $e->url($link) ?>" title="<?= $e->attr($label) ?>">x</a>'
            . '<script type="application/ld+json"><?= $e->jsonLd($graph) ?></script>';

        self::assertSame($source, $this->compiler()->compile($source));
    }

    public function testAcceptsASafeHtmlValueInATextPosition(): void
    {
        $source = '<div><?= $slot->toString() ?></div>';

        self::assertSame($source, $this->compiler()->compile($source));
    }

    public function testAcceptsControlFlowAroundApprovedSinks(): void
    {
        $source = '<?php if ($visible): ?><p><?= $e->html($title) ?></p><?php endif; ?>';

        self::assertSame($source, $this->compiler()->compile($source));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejectedTemplates(): iterable
    {
        yield 'bare variable in text' => ['<p><?= $title ?></p>', 'unescaped output'];
        yield 'concatenation in text' => ['<p><?= $a . $b ?></p>', 'unescaped output'];
        yield 'raw echo statement' => ['<p><?php echo $title; ?></p>', 'unescaped output'];
        yield 'function call in text' => ['<p><?= strtoupper($t) ?></p>', 'unescaped output'];
        yield 'html sink in an attribute' => ['<a title="<?= $e->html($t) ?>">x</a>', 'not safe in a attr context'];
        yield 'html sink in a url attribute' => ['<a href="<?= $e->html($t) ?>">x</a>', 'not safe in a url context'];
        yield 'attr sink in json-ld' => ['<script type="application/ld+json"><?= $e->attr($t) ?></script>', 'not safe in a jsonld context'];
        yield 'html sink in a script body' => ['<script>var a = <?= $e->html($t) ?></script>', 'no sink is safe in a script context'];
        yield 'html sink in a style body' => ['<style>a{color:<?= $e->html($t) ?>}</style>', 'no sink is safe in a style context'];
        yield 'unknown helper' => ['<p><?= $e->evil($title) ?></p>', 'unknown helper "evil"'];
    }

    #[DataProvider('rejectedTemplates')]
    public function testRejectsATemplateThatCouldEmitUnsafeOutput(string $source, string $expectedMessage): void
    {
        try {
            $this->compiler()->compile($source);
            self::fail('the template should not compile');
        } catch (TemplateCompileError $error) {
            self::assertStringContainsString($expectedMessage, $error->getMessage());
        }
    }

    public function testTheErrorNamesTheLine(): void
    {
        $source = "<p>fine</p>\n<p>also fine</p>\n<p><?= \$title ?></p>";

        try {
            $this->compiler()->compile($source);
            self::fail('the template should not compile');
        } catch (TemplateCompileError $error) {
            self::assertStringContainsString('Line 3', $error->getMessage());
        }
    }

    public function testAnAlternateAttributeNameIsStillAnAttributeContext(): void
    {
        $this->expectException(TemplateCompileError::class);

        $this->compiler()->compile('<div data-label="<?= $e->html($t) ?>">x</div>');
    }

    public function testAPlainTextTemplateCompiles(): void
    {
        $source = '<h1>Static heading</h1>';

        self::assertSame($source, $this->compiler()->compile($source));
    }
}
