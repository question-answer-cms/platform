<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Single subsystem check invoked by `HealthEndpointController` (INS-005).
 */
interface HealthProbe
{
    public function check(): HealthCheckResult;
}
