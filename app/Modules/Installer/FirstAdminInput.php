<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Validated first-administrator registration input enforcing the password policy (INS-003).
 */
final readonly class FirstAdminInput
{
    public const MIN_PASSWORD_LENGTH = 12;
    private const PASSPHRASE_LENGTH = 16;

    public function __construct(
        public string $email,
        public string $handle,
        public string $displayName,
        public string $password,
    ) {
        if (filter_var($this->email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid administrator email address is required.');
        }

        if (preg_match('/^[a-z0-9][a-z0-9._-]{1,31}$/i', $this->handle) !== 1) {
            throw new InvalidArgumentException('Administrator handle must be 2-32 alphanumeric characters.');
        }

        if (trim($this->displayName) === '') {
            throw new InvalidArgumentException('Administrator display name must not be empty.');
        }

        self::assertPasswordPolicy($this->password, $this->email, $this->handle);
    }

    private static function assertPasswordPolicy(string $password, string $email, string $handle): void
    {
        $length = strlen($password);

        if ($length < self::MIN_PASSWORD_LENGTH || trim($password) === '') {
            throw new InvalidArgumentException('Administrator password must be at least 12 characters long.');
        }

        $lower = strtolower($password);

        if (str_contains($lower, strtolower($email)) || str_contains($lower, strtolower($handle))) {
            throw new InvalidArgumentException('Administrator password must not contain the email or handle.');
        }

        if ($length >= self::PASSPHRASE_LENGTH) {
            return;
        }

        $classes = 0;
        $classes += preg_match('/[a-z]/', $password) === 1 ? 1 : 0;
        $classes += preg_match('/[A-Z]/', $password) === 1 ? 1 : 0;
        $classes += preg_match('/[0-9]/', $password) === 1 ? 1 : 0;
        $classes += preg_match('/[^a-zA-Z0-9]/', $password) === 1 ? 1 : 0;

        if ($classes < 3) {
            throw new InvalidArgumentException(
                'Administrator password under 16 characters must include at least three character classes.',
            );
        }
    }
}
