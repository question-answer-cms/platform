<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Persistence contract for installed extension lifecycle records (EXT-002).
 */
interface ExtensionStateStore
{
    public function find(string $id): ?ExtensionRecord;

    /**
     * @return array<string, ExtensionRecord>
     */
    public function all(): array;

    public function save(ExtensionRecord $record): void;

    public function delete(string $id): void;
}
