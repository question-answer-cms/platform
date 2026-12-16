<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Persistence boundary for site settings and SecretBox-encrypted secret envelopes (ADMIN-004).
 */
interface SettingsStore
{
    /**
     * @return array<string, mixed>
     */
    public function load(): array;

    /**
     * @param array<string, mixed> $values
     */
    public function save(array $values): void;
}
