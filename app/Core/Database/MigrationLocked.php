<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use RuntimeException;

/**
 * Another process is already migrating this database.
 *
 * Concurrent migrations are how a schema ends up half-applied: two runners read the same
 * applied set, both decide to run the same migration, and one of them fails halfway. The
 * lock makes the second runner stop before it touches anything.
 */
final class MigrationLocked extends RuntimeException
{
}
