<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable backup manifest persisted in private storage with per-file and per-table SHA-256 checksums (UPD-003).
 */
final readonly class BackupManifest
{
    /**
     * @param array<string, string> $files         Relative path => SHA-256 hex digest.
     * @param array<string, string> $tables        Table name => SHA-256 hex digest of table snapshot JSON.
     * @param list<string>          $pendingFiles  Relative paths not yet copied (empty when completed).
     * @param list<string>          $pendingTables Table names not yet dumped (empty when completed).
     */
    public function __construct(
        public string $backupId,
        public string $fromVersion,
        public int $createdAt,
        public bool $completed,
        public array $files,
        public array $tables,
        public array $pendingFiles,
        public array $pendingTables,
        public string $manifestChecksum,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'backupId' => $this->backupId,
            'fromVersion' => $this->fromVersion,
            'createdAt' => $this->createdAt,
            'completed' => $this->completed,
            'files' => $this->files,
            'tables' => $this->tables,
            'pendingFiles' => $this->pendingFiles,
            'pendingTables' => $this->pendingTables,
            'manifestChecksum' => $this->manifestChecksum,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $files = [];
        if (is_array($data['files'] ?? null)) {
            foreach ($data['files'] as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $files[$k] = $v;
                }
            }
        }

        $tables = [];
        if (is_array($data['tables'] ?? null)) {
            foreach ($data['tables'] as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $tables[$k] = $v;
                }
            }
        }

        $pendingFiles = [];
        if (is_array($data['pendingFiles'] ?? null)) {
            foreach ($data['pendingFiles'] as $v) {
                if (is_string($v)) {
                    $pendingFiles[] = $v;
                }
            }
        }

        $pendingTables = [];
        if (is_array($data['pendingTables'] ?? null)) {
            foreach ($data['pendingTables'] as $v) {
                if (is_string($v)) {
                    $pendingTables[] = $v;
                }
            }
        }

        return new self(
            backupId: is_string($data['backupId'] ?? null) ? $data['backupId'] : '',
            fromVersion: is_string($data['fromVersion'] ?? null) ? $data['fromVersion'] : '',
            createdAt: is_int($data['createdAt'] ?? null) ? $data['createdAt'] : 0,
            completed: ($data['completed'] ?? false) === true,
            files: $files,
            tables: $tables,
            pendingFiles: $pendingFiles,
            pendingTables: $pendingTables,
            manifestChecksum: is_string($data['manifestChecksum'] ?? null) ? $data['manifestChecksum'] : '',
        );
    }
}
