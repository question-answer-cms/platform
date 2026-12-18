<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Shared-hosting-compatible database snapshot and restore contract used by UpdateBackupService (UPD-003).
 */
interface BackupDatabaseAdapter
{
    /**
     * Return deterministic sorted list of database table names to snapshot.
     *
     * @return list<string>
     */
    public function listTables(): array;

    /**
     * Export one table's schema DDL and rows.
     *
     * @return array{schema: string, rows: list<array<string, mixed>>}
     */
    public function dumpTable(string $table): array;

    /**
     * Restore one table's schema and rows from a verified backup snapshot.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function restoreTable(string $table, string $schema, array $rows): void;
}
