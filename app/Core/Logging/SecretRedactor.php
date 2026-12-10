<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

use QuestionAnswer\Contracts\Logging\Redactor;
use Stringable;

/**
 * Scrubs secrets out of log entries before they are written.
 *
 * Two independent mechanisms, because each catches what the other misses:
 *
 * 1. **Registered secrets** — a value the application knows is sensitive (a database password from
 *    configuration, an API key from the environment) is registered once and replaced wherever it
 *    appears, in a message or buried in context. This is exact and has no false positives.
 * 2. **Shape-based scrubbing** — bearer tokens, credentials in a URL, and `password=…` pairs are
 *    removed by pattern, which catches the secret nobody remembered to register.
 *
 * Key names are also redacted wholesale: a value under `password`, `token`, `authorization`,
 * `cookie` or a dozen similar names is replaced regardless of its content, because the name is the
 * strongest available signal and a wrong guess here is a leak.
 *
 * **Short registered secrets are refused.** Redacting a two-character "secret" would replace every
 * occurrence of those characters in every message, turning the log into unreadable noise — the
 * practical result of which is that the redactor gets switched off.
 */
final class SecretRedactor implements Redactor
{
    public const PLACEHOLDER = '[REDACTED]';

    /**
     * Below this length a "secret" is more likely to be a common substring than a credential.
     */
    public const MINIMUM_SECRET_LENGTH = 6;

    /**
     * Substrings of context keys whose values are always redacted.
     */
    public const SENSITIVE_KEY_PATTERN = '/password|passwd|pwd|secret|token|authorization|auth|api[-_]?key|apikey|cookie|session|csrf|private[-_]?key|credential|signature/i';

    /**
     * @var list<string>
     */
    private array $secrets = [];

    public function registerSecret(string $secret): void
    {
        if (strlen($secret) < self::MINIMUM_SECRET_LENGTH) {
            return;
        }

        if (!in_array($secret, $this->secrets, true)) {
            $this->secrets[] = $secret;
        }
    }

    public function redactString(string $input): string
    {
        $output = $input;

        // Longest first, so a secret that contains another is replaced as a whole.
        $secrets = $this->secrets;
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($secrets as $secret) {
            $output = str_replace($secret, self::PLACEHOLDER, $output);
        }

        return $this->scrubPatterns($output);
    }

    public function redactContext(array $context): array
    {
        $redacted = [];

        foreach ($context as $key => $value) {
            $redacted[$key] = preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1
                ? self::PLACEHOLDER
                : $this->redactValue($value);
        }

        return $redacted;
    }

    public function hasSecrets(): bool
    {
        return $this->secrets !== [];
    }

    private function redactValue(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            return $this->redactString($value);
        }

        if (is_array($value)) {
            /** @var array<array-key, mixed> $value */
            return $this->redactContext($value);
        }

        // An object can carry a secret in a private property; replacing it wholesale is the only
        // safe option, and a log entry needs its type rather than its contents.
        if ($value instanceof Stringable) {
            return $this->redactString((string) $value);
        }

        return '[object ' . get_debug_type($value) . ']';
    }

    private function scrubPatterns(string $input): string
    {
        // A scheme token: "Authorization: Bearer abc123…" and friends.
        $output = preg_replace(
            '/\b(Bearer|Basic|Digest|Token)\s+[A-Za-z0-9._~+\/=-]{8,}/i',
            '$1 ' . self::PLACEHOLDER,
            $input
        ) ?? $input;

        // Credentials embedded in a URL: scheme://user:pass@host.
        $output = preg_replace(
            '#\b([a-z][a-z0-9+.\-]*://)[^:/\s@]+:[^@/\s]+@#i',
            '$1' . self::PLACEHOLDER . '@',
            $output
        ) ?? $output;

        // name=value or name: value for a sensitive name.
        return preg_replace(
            '/\b(password|passwd|pwd|secret|token|api[_-]?key|apikey|authorization|cookie|session[_-]?id|csrf|client[_-]?secret)\s*[=:]\s*[^\s,;&"\'\)]+/i',
            '$1=' . self::PLACEHOLDER,
            $output
        ) ?? $output;
    }
}
