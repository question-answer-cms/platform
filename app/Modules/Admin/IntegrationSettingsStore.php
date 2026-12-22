<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Persistence boundary for admin extension, API/MCP token, AI provider, and MCP settings (ADMIN-007).
 */
interface IntegrationSettingsStore
{
    /**
     * @return list<array{id: string, name: string, version: string, enabled: bool, safeMode: bool}>
     */
    public function listExtensions(): array;

    public function setExtensionEnabled(string $extensionId, bool $enabled): bool;

    public function saveToken(AdminTokenRecord $record): void;

    /**
     * @return list<AdminTokenRecord>
     */
    public function listTokens(?string $kind = null): array;

    public function findTokenById(string $tokenId): ?AdminTokenRecord;

    public function revokeToken(string $tokenId, int $revokedAt): bool;

    /**
     * @return array<string, mixed>
     */
    public function loadAiSettings(): array;

    /**
     * @param array<string, mixed> $settings
     */
    public function saveAiSettings(array $settings): void;

    /**
     * @return array<string, mixed>
     */
    public function loadMcpSettings(): array;

    /**
     * @param array<string, mixed> $settings
     */
    public function saveMcpSettings(array $settings): void;
}
