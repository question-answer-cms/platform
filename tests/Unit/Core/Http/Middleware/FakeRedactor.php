<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http\Middleware;

use QuestionAnswer\Contracts\Logging\Redactor;

/**
 * A Redactor double that masks exactly the secrets a test registers.
 */
final class FakeRedactor implements Redactor
{
    /**
     * @var list<string>
     */
    private array $secrets = [];

    public function registerSecret(string $secret): void
    {
        $this->secrets[] = $secret;
    }

    public function redactContext(array $context): array
    {
        $redacted = [];

        foreach ($context as $key => $value) {
            $redacted[$key] = is_string($value) ? $this->redactString($value) : $value;
        }

        return $redacted;
    }

    public function redactString(string $input): string
    {
        $output = $input;

        foreach ($this->secrets as $secret) {
            $output = str_replace($secret, '[redacted]', $output);
        }

        return (string) preg_replace('/Bearer\s+[A-Za-z0-9._-]+/', 'Bearer [redacted]', $output);
    }
}
