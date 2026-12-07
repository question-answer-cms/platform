<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Module;

use RuntimeException;

/**
 * A module graph that cannot be compiled.
 *
 * Every case this represents is a build failure — a duplicate module, two modules claiming
 * the same route, or a route pointing at a service nobody registered. Templates, routes and
 * listeners are compiled once at deploy time, so a defect here must stop the build rather
 * than surface as a 500 in production (ADR 0004 D2, D8).
 */
final class ModuleBuildFailed extends RuntimeException
{
}
