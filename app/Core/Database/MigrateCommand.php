<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use Closure;
use QuestionAnswer\Contracts\Database\Migration;
use Throwable;

/**
 * The `migrate` command shared by `bin/qa` and the browser installer.
 *
 * Both callers run the same code path, which is the point: an installer that applied a
 * different sequence than the CLI is how a host ends up in a state the upgrade cannot
 * reproduce. The command owns only presentation and exit codes; the runner owns the rules.
 *
 * Exit codes: 0 success, 1 migration failed, 2 another process holds the lock.
 */
final class MigrateCommand
{
    /**
     * @param list<Migration>             $migrations
     * @param Closure(string): void       $write
     */
    public function __construct(
        private readonly MigrationRunner $runner,
        private readonly array $migrations,
        private readonly Closure $write,
    ) {
    }

    public function run(bool $down = false): int
    {
        try {
            $report = $down
                ? $this->runner->down($this->migrations)
                : $this->runner->up($this->migrations);
        } catch (MigrationLocked $locked) {
            ($this->write)($locked->getMessage());

            return 2;
        } catch (MigrationFailed $failed) {
            ($this->write)($failed->getMessage());

            return 1;
        } catch (Throwable $exception) {
            ($this->write)('Migration aborted: ' . $exception->getMessage());

            return 1;
        }

        $verb = $down ? 'Reverted' : 'Applied';

        foreach ($report->applied as $version) {
            ($this->write)($verb . ' ' . $version);
        }

        foreach ($report->skipped as $version) {
            ($this->write)('Skipped ' . $version . ' (already applied)');
        }

        foreach ($report->irreversibleSkipped as $version) {
            ($this->write)('Kept ' . $version . ' (irreversible; reverse it manually)');
        }

        if ($report->nothingToDo() && $report->skipped === [] && $report->irreversibleSkipped === []) {
            ($this->write)('Nothing to migrate.');
        }

        return 0;
    }
}
