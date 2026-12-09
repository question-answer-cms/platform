<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

use InvalidArgumentException;
use MessageFormatter;

/**
 * Renders ICU MessageFormat patterns, with a documented fallback when `intl` is absent.
 *
 * `intl` is an **optional** extension in the hosting baseline, so the framework cannot require
 * it — but it also cannot silently render `{count, plural, …}` as literal text on a host
 * without it. The fallback therefore supports the subset the core catalogues use:
 * `{name}` substitution, `{name, plural, …}` with the CLDR keywords and explicit `=N` cases,
 * and `{name, select, …}`. Anything outside that subset is a formatting error, not a
 * half-rendered string.
 *
 * The fallback is deliberately not a full ICU implementation: ADR 0001 records reduced plural
 * handling without `intl` as an accepted, documented degradation. What it must never do is
 * produce a message that looks translated but contains raw pattern syntax.
 */
final class IcuMessageFormatter
{
    /**
     * @param bool $preferIntl When false the deterministic fallback is used even if `intl` exists,
     *                         which is what makes the fallback testable on a host that has intl.
     */
    public function __construct(
        private readonly bool $preferIntl = true,
    ) {
    }

    /**
     * @param array<string, string|int|float> $parameters
     *
     * @throws InvalidArgumentException When the pattern cannot be rendered or a parameter is missing.
     */
    public function format(string $pattern, array $parameters, string $locale): string
    {
        if ($this->preferIntl && class_exists(MessageFormatter::class)) {
            return $this->formatWithIntl($pattern, $parameters, $locale);
        }

        return $this->render($pattern, $parameters);
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function formatWithIntl(string $pattern, array $parameters, string $locale): string
    {
        // MessageFormatter validates the locale itself; an invalid one must fail closed rather
        // than fall back to the default locale silently.
        if (@preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $locale) !== 1) {
            throw new InvalidArgumentException(sprintf('Cannot format a message for locale "%s".', $locale));
        }

        try {
            $formatter = MessageFormatter::create($locale, $pattern);
            // `create()` is typed as non-nullable by the intl stubs but returns null on an invalid
            // pattern, so the call is wrapped rather than guarded by a check PHPStan rejects.
            $rendered = $formatter->format($parameters);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('The message pattern is not valid ICU MessageFormat.', 0, $exception);
        }

        if ($rendered === false) {
            throw new InvalidArgumentException('The message could not be formatted.');
        }

        return $rendered;
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function render(string $pattern, array $parameters): string
    {
        $output = '';
        $length = strlen($pattern);
        $index = 0;

        while ($index < $length) {
            if ($pattern[$index] === "'") {
                $closing = strpos($pattern, "'", $index + 1);

                if ($closing !== false) {
                    $quoted = substr($pattern, $index + 1, $closing - $index - 1);

                    // ICU treats a quoted block as literal only when it contains pattern syntax;
                    // an apostrophe in ordinary prose stays an apostrophe.
                    if (str_contains($quoted, '{') || str_contains($quoted, '}')) {
                        $output .= $quoted;
                        $index = $closing + 1;

                        continue;
                    }
                }

                $output .= $pattern[$index];
                $index++;

                continue;
            }

            if ($pattern[$index] !== '{') {
                $output .= $pattern[$index];
                $index++;

                continue;
            }

            [$expression, $index] = self::consumeBraced($pattern, $index);
            $output .= $this->renderExpression($expression, $parameters);
        }

        return $output;
    }

    /**
     * Return the contents of the braced group starting at `$start`, and the index after it.
     *
     * @return array{string, int}
     */
    private static function consumeBraced(string $pattern, int $start): array
    {
        $depth = 0;
        $length = strlen($pattern);

        for ($index = $start; $index < $length; $index++) {
            if ($pattern[$index] === '{') {
                $depth++;

                continue;
            }

            if ($pattern[$index] !== '}') {
                continue;
            }

            $depth--;

            if ($depth === 0) {
                return [substr($pattern, $start + 1, $index - $start - 1), $index + 1];
            }
        }

        throw new InvalidArgumentException('Unbalanced braces in a message pattern.');
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function renderExpression(string $expression, array $parameters): string
    {
        $parts = explode(',', $expression, 2);
        $name = trim($parts[0]);

        if ($name === '') {
            throw new InvalidArgumentException('A message placeholder must name a parameter.');
        }

        if (!array_key_exists($name, $parameters)) {
            throw new InvalidArgumentException(sprintf('The message parameter "%s" is missing.', $name));
        }

        $value = $parameters[$name];

        if (count($parts) === 1) {
            return (string) $value;
        }

        $rest = trim($parts[1]);

        if (preg_match('/^plural\s*,\s*(.*)$/s', $rest, $matches) === 1) {
            return $this->renderPlural($matches[1], (int) $value, $parameters);
        }

        if (preg_match('/^select\s*,\s*(.*)$/s', $rest, $matches) === 1) {
            return $this->renderSelect($matches[1], (string) $value, $parameters);
        }

        // A type such as "number" that the fallback does not implement must not be emitted as
        // raw pattern text.
        throw new InvalidArgumentException(sprintf(
            'The message placeholder "%s" uses an unsupported format type and intl is not available.',
            $name
        ));
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function renderPlural(string $options, int $count, array $parameters): string
    {
        $branches = self::parseOptions($options);

        $exact = '=' . $count;

        if (isset($branches[$exact])) {
            return str_replace('#', (string) $count, $this->render($branches[$exact], $parameters));
        }

        $category = match (true) {
            $count === 0 && isset($branches['zero']) => 'zero',
            $count === 1 && isset($branches['one']) => 'one',
            $count === 2 && isset($branches['two']) => 'two',
            default => 'other',
        };

        $message = $branches[$category] ?? $branches['other'] ?? null;

        if ($message === null) {
            throw new InvalidArgumentException('A plural message has no matching branch and no "other".');
        }

        return str_replace('#', (string) $count, $this->render($message, $parameters));
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function renderSelect(string $options, string $value, array $parameters): string
    {
        $branches = self::parseOptions($options);
        $message = $branches[$value] ?? $branches['other'] ?? null;

        if ($message === null) {
            throw new InvalidArgumentException('A select message has no matching branch and no "other".');
        }

        return $this->render($message, $parameters);
    }

    /**
     * Parse `key {message} key {message}` into an ordered map.
     *
     * @return array<string, string>
     */
    private static function parseOptions(string $options): array
    {
        $branches = [];
        $length = strlen($options);
        $index = 0;

        while ($index < $length) {
            while ($index < $length && ctype_space($options[$index])) {
                $index++;
            }

            if ($index >= $length) {
                break;
            }

            $keyStart = $index;

            while ($index < $length && $options[$index] !== '{') {
                $index++;
            }

            $key = trim(substr($options, $keyStart, $index - $keyStart));

            if ($key === '' || $index >= $length) {
                throw new InvalidArgumentException('A message option is malformed.');
            }

            [$message, $index] = self::consumeBraced($options, $index);
            $branches[$key] = $message;
        }

        return $branches;
    }
}
