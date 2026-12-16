<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Persistence boundary for admin privacy requests, maintenance mode, and failed job retries (ADMIN-006).
 */
interface PrivacyAndMaintenanceStore
{
    public function findPrivacyRequest(string $requestId): ?PrivacyRequestRecord;

    /**
     * @return list<PrivacyRequestRecord>
     */
    public function listPrivacyRequests(?string $status = null): array;

    public function completePrivacyExport(
        string $requestId,
        string $handledBy,
        int $handledAt,
    ): PrivacyRequestRecord;

    public function completePrivacyDeletion(
        string $requestId,
        string $handledBy,
        int $handledAt,
    ): PrivacyRequestRecord;

    public function getMaintenanceState(): MaintenanceState;

    public function setMaintenanceState(MaintenanceState $state): MaintenanceState;

    /**
     * Re-enqueue a failed background job for retry. Returns false if the job does not exist.
     */
    public function retryFailedJob(string $jobId): bool;
}
