<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * A small offline list of the most common passwords, checked case-insensitively.
 *
 * This is the **breached-list check in its offline form**: a starter list of the canonical weak
 * passwords, so a new installation rejects `password` and `123456789012` with no network call and
 * no third-party dependency. A real deployment should replace the list with an imported corpus (the
 * HIBP top list is the usual source) — the class is deliberately small and data-only so that swap
 * is a data change, not a code change.
 *
 * It is not a breach feed. Claiming otherwise would be the kind of overstatement that gets a
 * security control trusted for work it does not do.
 */
final class CommonPasswordChecker
{
    /**
     * Canonical weak passwords. Sorted, lowercase.
     *
     * @var list<string>
     */
    public const STARTER_LIST = [
        '123456',
        '123456789012',
        '1234567890123',
        '12345678901234',
        'admin1234567',
        'changeme1234',
        'iloveyou1234',
        'letmein12345',
        'password',
        'password1234',
        'password12345',
        'qwertyuiop12',
        'qwertyuiopas',
        'welcome12345',
    ];

    /**
     * @var array<string, true>
     */
    private array $known;

    /**
     * @param list<string>|null $passwords Override the starter list, for deployments with their own corpus.
     */
    public function __construct(?array $passwords = null)
    {
        $known = [];

        foreach ($passwords ?? self::STARTER_LIST as $password) {
            $known[mb_strtolower($password)] = true;
        }

        $this->known = $known;
    }

    public function isCommon(string $password): bool
    {
        return isset($this->known[mb_strtolower($password)]);
    }

    public function size(): int
    {
        return count($this->known);
    }
}
