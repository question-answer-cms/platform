<?php

/**
 * The migration list a fresh install and an upgrade both apply.
 *
 * Ordered by version at run time, not by position here, so appending is safe. Declaring the
 * list in one file (rather than each module discovering its own) is what lets the installer
 * and `bin/qa migrate` share exactly one sequence.
 *
 * Entries are `Migration` implementation class names.
 *
 * @return list<class-string>
 */

declare(strict_types=1);

return [
    // Core migrations are added here as the schema tasks land (DB-003 onwards).
];
