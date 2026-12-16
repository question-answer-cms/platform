<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies UI-003: nested threads (question, answer, clarification, reply) with indentation
 * capped at three levels and "Show more" for deeper branches, zero-JS POST composer,
 * progressive JS keyboard/collapse behavior, and XSS/URL safety.
 */
final class NestedThreadsAndComposerTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-thread-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/questions', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['thread.php', 'composer.php'] as $name) {
            $path = $this->compiledDir . '/questions/' . $name;
            if (is_file($path)) {
                unlink($path);
            }
        }

        foreach ([$this->compiledDir . '/questions', $this->compiledDir] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function compileTemplate(string $relative): void
    {
        $source = file_get_contents($this->root() . '/resources/views/' . $relative);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/' . $relative, $compiler->compile($source));
    }

    public function testDeepThreadCapsVisualIndentationAtThreeLevelsAndShowsContinueLink(): void
    {
        $this->compileTemplate('questions/thread.php');
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('questions/thread', [
            'threadHeading' => 'Discussion',
            'nodes' => [
                [
                    'id' => '1',
                    'type' => 'question',
                    'depth' => 0,
                    'authorName' => 'Alice',
                    'createdAt' => '2026-12-10',
                    'locale' => 'en',
                    'bodyHtml' => SafeHtml::fromSanitized('<p>How do compiled routes work?</p>'),
                    'permalinkUrl' => '#node-1',
                    'replyUrl' => '/questions/1/reply?parent=1',
                    'replyLabel' => 'Reply',
                    'continueThreadUrl' => null,
                    'continueThreadLabel' => null,
                    'childBranchId' => 'branch-1',
                    'hiddenRepliesLabel' => '4 replies hidden',
                    'collapseLabel' => 'Hide replies',
                    'status' => 'published',
                    'placeholderText' => null,
                    'accepted' => false,
                ],
                [
                    'id' => '2',
                    'type' => 'answer',
                    'depth' => 1,
                    'authorName' => 'Bob',
                    'createdAt' => '2026-12-11',
                    'locale' => 'en',
                    'bodyHtml' => SafeHtml::fromSanitized('<p>ArtifactCompiler writes static PHP arrays.</p>'),
                    'permalinkUrl' => '#node-2',
                    'replyUrl' => '/questions/1/reply?parent=2',
                    'replyLabel' => 'Clarify',
                    'continueThreadUrl' => null,
                    'continueThreadLabel' => null,
                    'childBranchId' => null,
                    'hiddenRepliesLabel' => null,
                    'collapseLabel' => null,
                    'status' => 'published',
                    'placeholderText' => null,
                    'accepted' => true,
                ],
                [
                    'id' => '3',
                    'type' => 'clarification',
                    'depth' => 2,
                    'authorName' => 'Carol',
                    'createdAt' => '2026-12-12',
                    'locale' => 'en',
                    'bodyHtml' => SafeHtml::fromSanitized('<p>Does it survive OPcache?</p>'),
                    'permalinkUrl' => '#node-3',
                    'replyUrl' => '/questions/1/reply?parent=3',
                    'replyLabel' => 'Reply',
                    'continueThreadUrl' => null,
                    'continueThreadLabel' => null,
                    'childBranchId' => null,
                    'hiddenRepliesLabel' => null,
                    'collapseLabel' => null,
                    'status' => 'published',
                    'placeholderText' => null,
                    'accepted' => false,
                ],
                [
                    'id' => '4',
                    'type' => 'reply',
                    'depth' => 3,
                    'authorName' => 'Dave',
                    'createdAt' => '2026-12-13',
                    'locale' => 'en',
                    'bodyHtml' => SafeHtml::fromSanitized('<p>Yes, via atomic pointer swap.</p>'),
                    'permalinkUrl' => '#node-4',
                    'replyUrl' => '/questions/1/reply?parent=4',
                    'replyLabel' => 'Reply',
                    'continueThreadUrl' => '/questions/1/branch/4',
                    'continueThreadLabel' => 'Show more (2 replies)',
                    'childBranchId' => null,
                    'hiddenRepliesLabel' => null,
                    'collapseLabel' => null,
                    'status' => 'published',
                    'placeholderText' => null,
                    'accepted' => false,
                ],
                [
                    'id' => '5',
                    'type' => 'reply',
                    'depth' => 5,
                    'authorName' => 'Eve',
                    'createdAt' => '2026-12-14',
                    'locale' => 'en',
                    'bodyHtml' => SafeHtml::fromSanitized('<p>Deep reply kept at visual depth 3.</p>'),
                    'permalinkUrl' => '#node-5',
                    'replyUrl' => null,
                    'replyLabel' => 'Reply',
                    'continueThreadUrl' => null,
                    'continueThreadLabel' => null,
                    'childBranchId' => null,
                    'hiddenRepliesLabel' => null,
                    'collapseLabel' => null,
                    'status' => 'moderated',
                    'placeholderText' => 'This reply was moderated.',
                    'accepted' => false,
                ],
            ],
        ]);

        // All four thread node types render with visual depth capped at 3 while true depth is preserved.
        self::assertStringContainsString('data-node-type="question" data-depth="0" data-true-depth="0"', $html);
        self::assertStringContainsString('data-node-type="answer" data-depth="1" data-true-depth="1"', $html);
        self::assertStringContainsString('data-node-type="clarification" data-depth="2" data-true-depth="2"', $html);
        self::assertStringContainsString('data-node-type="reply" data-depth="3" data-true-depth="3"', $html);
        self::assertStringContainsString('data-node-type="reply" data-depth="3" data-true-depth="5"', $html);

        // "Show more" affordance appears for deeper branches at depth >= 3.
        self::assertStringContainsString('class="qa-thread-continue" href="/questions/1/branch/4">Show more (2 replies)</a>', $html);

        // Keyboard-accessible native button toggle with aria-expanded & aria-controls, focusable heading anchors.
        self::assertStringContainsString('type="button" class="qa-thread-toggle" aria-expanded="true" aria-controls="branch-1"', $html);
        self::assertStringContainsString('<h3 id="node-1" class="qa-thread-node-heading" tabindex="-1">', $html);

        // Moderated node keeps its slot with an explicit placeholder and hides raw body.
        self::assertStringContainsString('<p class="qa-thread-placeholder">This reply was moderated.</p>', $html);
        self::assertStringNotContainsString('Deep reply kept at visual depth 3.', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function testComposerWorksWithoutJavaScriptAndEscapesErrorsAndTokens(): void
    {
        $this->compileTemplate('questions/composer.php');
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('questions/composer', [
            'heading' => 'Post an answer',
            'actionUrl' => '/questions/1/answers',
            'csrfToken' => 'placeholder-csrf-token',
            'parentId' => '1',
            'nodeType' => 'answer',
            'bodyLabel' => 'Your answer',
            'bodyHint' => 'Plain text or Markdown; Ctrl+Enter to submit.',
            'bodyValue' => 'Use <script>alert(1)</script> carefully.',
            'submitLabel' => 'Post answer',
            'errors' => ['Answer body is too short.'],
        ]);

        // Works without JavaScript: native POST form with CSRF, parent_id, bound label, required textarea, submit button.
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('method="post" action="/questions/1/answers"', $html);
        self::assertStringContainsString('<input type="hidden" name="_csrf" value="placeholder-csrf-token">', $html);
        self::assertStringContainsString('<input type="hidden" name="parent_id" value="1" data-composer-parent="true">', $html);
        self::assertStringContainsString('<label class="qa-composer-label" for="qa-composer-body">Your answer</label>', $html);
        self::assertStringContainsString('id="qa-composer-body" class="qa-composer-textarea" name="body" rows="6" maxlength="20000" required aria-describedby="qa-composer-hint" aria-invalid="true"', $html);
        self::assertStringContainsString('<button class="qa-button qa-button-primary" type="submit">Post answer</button>', $html);
        self::assertStringContainsString('<div class="qa-form-errors" role="alert">', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testPublicThreadComposerScriptMatchesSourceAndPassesKeyboardAndCollapseBehavior(): void
    {
        $sourcePath = $this->root() . '/resources/assets/js/thread-composer.js';
        $publicPath = $this->root() . '/public/assets/thread-composer.js';

        $source = file_get_contents($sourcePath);
        $public = file_get_contents($publicPath);
        self::assertIsString($source);
        self::assertSame($source, $public);

        $nodeBinary = PHP_OS_FAMILY === 'Windows' ? 'where node' : 'command -v node';
        $whichOut = [];
        $whichCode = 1;
        exec($nodeBinary . ' 2>&1', $whichOut, $whichCode);

        if ($whichCode !== 0) {
            return;
        }

        $script = <<<'JS'
const assert = require('assert');
const tc = require(process.argv[2]);

// Visual depth cap at 3 levels.
assert.strictEqual(tc.computeVisualDepth(0), 0);
assert.strictEqual(tc.computeVisualDepth(2), 2);
assert.strictEqual(tc.computeVisualDepth(3), 3);
assert.strictEqual(tc.computeVisualDepth(7), 3);
assert.strictEqual(tc.computeVisualDepth(-2), 0);

// Continue thread link appears only at depth >= 3 with hidden replies.
assert.strictEqual(tc.shouldShowContinueThread(2, 5), false);
assert.strictEqual(tc.shouldShowContinueThread(3, 0), false);
assert.strictEqual(tc.shouldShowContinueThread(3, 2), true);

// Keyboard submission: Ctrl/Cmd+Enter submits, plain Enter or IME composing does not.
assert.strictEqual(tc.shouldSubmitOnKeydown({ key: 'Enter', ctrlKey: true, isComposing: false }), true);
assert.strictEqual(tc.shouldSubmitOnKeydown({ key: 'Enter', metaKey: true, isComposing: false }), true);
assert.strictEqual(tc.shouldSubmitOnKeydown({ key: 'Enter', ctrlKey: false, metaKey: false }), false);
assert.strictEqual(tc.shouldSubmitOnKeydown({ key: 'Enter', ctrlKey: true, isComposing: true }), false);
assert.strictEqual(tc.shouldSubmitOnKeydown({ key: 'Enter', ctrlKey: true, keyCode: 229 }), false);

// Toggle collapse updates aria-expanded, hidden state, and polite live region without focus change.
const attrs = {
  'aria-expanded': 'true',
  'data-collapse-label': 'Hide replies',
  'data-hidden-label': '3 replies hidden',
};
const button = {
  getAttribute: (k) => attrs[k] ?? null,
  setAttribute: (k, v) => { attrs[k] = v; },
  textContent: 'Hide replies',
};
const branch = { hidden: false };
const live = { textContent: '' };

assert.strictEqual(tc.toggleThreadBranch(button, branch, live), false);
assert.strictEqual(attrs['aria-expanded'], 'false');
assert.strictEqual(branch.hidden, true);
assert.strictEqual(button.textContent, '3 replies hidden');
assert.strictEqual(live.textContent, '3 replies hidden');

assert.strictEqual(tc.toggleThreadBranch(button, branch, live), true);
assert.strictEqual(attrs['aria-expanded'], 'true');
assert.strictEqual(branch.hidden, false);
assert.strictEqual(button.textContent, 'Hide replies');

console.log('THREAD_COMPOSER_OK');
JS;

        $tmpScript = $this->compiledDir . '/thread-composer-check.cjs';
        file_put_contents($tmpScript, $script);

        try {
            $cmd = sprintf('node %s %s 2>&1', escapeshellarg($tmpScript), escapeshellarg($publicPath));
            $output = [];
            $exitCode = 1;
            exec($cmd, $output, $exitCode);

            self::assertSame(0, $exitCode, implode("\n", $output));
            self::assertStringContainsString('THREAD_COMPOSER_OK', implode("\n", $output));
        } finally {
            if (is_file($tmpScript)) {
                unlink($tmpScript);
            }
        }
    }
}
