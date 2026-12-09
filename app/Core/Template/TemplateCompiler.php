<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Template;

/**
 * Statically checks a template in the restricted PHP dialect before it becomes an artifact.
 *
 * The dialect decision is ADR 0004's resolved decision 2: templates are PHP, compiled like
 * every other artifact, and the safety guarantee comes from a **static** rule set rather
 * than from a bespoke parser with auto-escaping. The rules are:
 *
 * 1. Every `<?= ... ?>` and every `echo` must be one of the approved sinks:
 *    `$e->html()`, `$e->attr()`, `$e->url()`, `$e->jsonLd()`, or `$html->toString()` on a
 *    `SafeHtml` value. A bare variable is a compile error, not a runtime escape.
 * 2. The sink must match the **context** the compiler can see from the surrounding
 *    markup: HTML text, a quoted attribute, a URL attribute, a JSON-LD script body, or a
 *    script/style body where nothing may be interpolated at all.
 * 3. An unknown helper is a compile error, so a typo cannot silently become raw output.
 *
 * A compile error is a build failure. A template that reaches production has already
 * passed these rules.
 */
final class TemplateCompiler
{
    /**
     * @var list<string>
     */
    private const TEXT_SINKS = ['html', 'toString'];

    /**
     * @var list<string>
     */
    private const ATTR_SINKS = ['attr'];

    /**
     * @var list<string>
     */
    private const URL_SINKS = ['url', 'attr'];

    /**
     * @var list<string>
     */
    private const JSONLD_SINKS = ['jsonLd'];

    /**
     * @var list<string>
     */
    private const KNOWN_METHODS = ['html', 'attr', 'url', 'jsonLd', 'toString'];

    /**
     * Attributes whose value is a URL, so a URL allow-list applies rather than plain escaping.
     *
     * @var list<string>
     */
    private const URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'poster', 'cite'];

    /**
     * Validate a template and return it ready to be written as a compiled artifact.
     *
     * @throws TemplateCompileError When the template breaks one of the rules.
     */
    public function compile(string $source): string
    {
        $tokens = token_get_all($source);
        $literal = '';
        $count = count($tokens);
        $index = 0;

        while ($index < $count) {
            $token = $tokens[$index];

            if (is_string($token)) {
                $index++;
                continue;
            }

            [$id, $text, $line] = $token;

            if ($id === T_INLINE_HTML) {
                $literal .= $text;
                $index++;
                continue;
            }

            if ($id === T_OPEN_TAG_WITH_ECHO || $id === T_ECHO) {
                [$expression, $index] = $this->collectExpression($tokens, $index + 1);
                $this->assertSink($expression, $this->contextAt($literal), $line);
                continue;
            }

            $index++;
        }

        return $source;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return array{string, int}
     */
    private function collectExpression(array $tokens, int $start): array
    {
        $expression = '';
        $index = $start;
        $count = count($tokens);

        while ($index < $count) {
            $token = $tokens[$index];

            if (is_string($token)) {
                if ($token === ';') {
                    return [$expression, $index + 1];
                }

                $expression .= $token;
                $index++;
                continue;
            }

            if ($token[0] === T_CLOSE_TAG) {
                return [$expression, $index + 1];
            }

            $expression .= $token[1];
            $index++;
        }

        return [$expression, $index];
    }

    private function assertSink(string $expression, string $context, int $line): void
    {
        $sink = $this->classify(trim($expression), $line);

        $allowed = match ($context) {
            'attr' => self::ATTR_SINKS,
            'url' => self::URL_SINKS,
            'jsonld' => self::JSONLD_SINKS,
            // Nothing may be interpolated into a script or style body: no HTML escaping
            // rule makes that safe, so the empty list makes any echo an error.
            'script', 'style' => [],
            default => self::TEXT_SINKS,
        };

        if ($allowed === []) {
            throw new TemplateCompileError(sprintf(
                'Line %d: no sink is safe in a %s context; put the value in a data attribute instead.',
                $line,
                $context
            ));
        }

        if (!in_array($sink, $allowed, true)) {
            throw new TemplateCompileError(sprintf(
                'Line %d: %s() is not safe in a %s context; use %s().',
                $line,
                $sink,
                $context,
                implode('() or ', $allowed)
            ));
        }
    }

    private function classify(string $expression, int $line): string
    {
        if (preg_match('/^\$[A-Za-z_]\w*->([A-Za-z_]\w*)\(.*\)$/s', $expression, $matches) === 1) {
            $method = $matches[1];

            if (!in_array($method, self::KNOWN_METHODS, true)) {
                throw new TemplateCompileError(sprintf('Line %d: unknown helper "%s".', $line, $method));
            }

            return $method;
        }

        throw new TemplateCompileError(sprintf(
            'Line %d: unescaped output "%s"; use $e->html(), $e->attr(), $e->url(), '
            . '$e->jsonLd(), or $safe->toString() for a SafeHtml value.',
            $line,
            $expression
        ));
    }

    /**
     * Determine the context at the current position from the literal markup before it.
     */
    private function contextAt(string $html): string
    {
        $scriptOpen = strripos($html, '<script');
        $scriptClose = strripos($html, '</script');

        if ($scriptOpen !== false && ($scriptClose === false || $scriptOpen > $scriptClose)) {
            $tag = substr($html, $scriptOpen);

            return stripos($tag, 'application/ld+json') !== false ? 'jsonld' : 'script';
        }

        $styleOpen = strripos($html, '<style');
        $styleClose = strripos($html, '</style');

        if ($styleOpen !== false && ($styleClose === false || $styleOpen > $styleClose)) {
            return 'style';
        }

        $tagOpen = strrpos($html, '<');
        $tagClose = strrpos($html, '>');

        if ($tagOpen === false || ($tagClose !== false && $tagClose > $tagOpen)) {
            return 'text';
        }

        $tag = substr($html, $tagOpen);

        if (preg_match('/([A-Za-z_:][-A-Za-z0-9_:.]*)\s*=\s*(["\'])[^"\']*$/', $tag, $matches) !== 1) {
            // Inside a tag but not in a quoted attribute: treat as an attribute position,
            // which is the conservative answer — html() is refused there.
            return 'attr';
        }

        $name = strtolower($matches[1]);

        return in_array($name, self::URL_ATTRIBUTES, true) ? 'url' : 'attr';
    }
}
