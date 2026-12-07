<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Template;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Contracts\Rendering\TemplateEngine;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use Throwable;

/**
 * Renders compiled template artifacts. No parsing happens on the request path.
 *
 * The engine resolves a template name to a file inside one directory and includes it.
 * There is no search path, no fallback chain and no directory scan — a name that does not
 * resolve to a file is an error, and the name is validated so it cannot escape the
 * directory. That is what makes a template name safe to derive from a route.
 */
final class CompiledTemplateEngine implements TemplateEngine
{
    public function __construct(
        private readonly ContextualEscaper $escaper,
        private readonly string $compiledDirectory,
    ) {
    }

    public function render(string $template, array $context = []): string
    {
        $file = rtrim($this->compiledDirectory, '/\\')
            . DIRECTORY_SEPARATOR
            . $this->fileName($template);

        if (!is_file($file)) {
            throw new InvalidArgumentException(sprintf('Unknown template "%s".', $template));
        }

        return $this->evaluate($file, $context + ['e' => $this->escaper]);
    }

    public function renderSlot(string $slotName, array $context = []): SafeHtml
    {
        // No extension contributes to a slot yet; the empty renderer is the defined
        // behaviour for a slot with no contributions (ADR 0004 contract table).
        return SafeHtml::fromSanitized('');
    }

    /**
     * Translate a template name into a relative file name, refusing anything that could
     * traverse out of the compiled directory.
     */
    private function fileName(string $template): string
    {
        $normalized = str_replace('::', '/', $template);

        if (
            $normalized === ''
            || str_contains($normalized, '..')
            || preg_match('#^[A-Za-z0-9_][A-Za-z0-9_/-]*$#', $normalized) !== 1
        ) {
            throw new InvalidArgumentException(sprintf('Template name "%s" is not allowed.', $template));
        }

        return $normalized . '.php';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function evaluate(string $file, array $context): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            self::includeTemplate($file, $context);
        } catch (Throwable $exception) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            throw $exception;
        }

        $output = ob_get_clean();

        return $output === false ? '' : $output;
    }

    /**
     * @param array<string, mixed> $__context
     */
    private static function includeTemplate(string $__file, array $__context): void
    {
        extract($__context, EXTR_SKIP);

        include $__file;
    }
}
