<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

/**
 * What one migration pass did.
 *
 * `applied` and `skipped` are separate because "already applied" and "just applied" mean
 * different things to an operator reading an upgrade log, and an irreversible migration
 * that a rollback could not undo must be named rather than silently left in place.
 */
final readonly class MigrationReport
{
    /**
     * @param list<string> $applied              Versions applied by this run.
     * @param list<string> $skipped              Versions already applied before this run.
     * @param list<string> $irreversibleSkipped  Versions a rollback left in place.
     */
    public function __construct(
        public array $applied = [],
        public array $skipped = [],
        public array $irreversibleSkipped = [],
    ) {
    }

    public function nothingToDo(): bool
    {
        return $this->applied === [];
    }
}
