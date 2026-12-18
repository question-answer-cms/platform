<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Rendering\Escaper;
use QuestionAnswer\Contracts\Rendering\SafeHtml;

/**
 * Immutable admin updater dashboard view model with safe HTML rendering (UPD-006).
 */
final readonly class AdminUpdaterView
{
    /**
     * @param list<string> $recoverySteps Documented recovery steps usable without the admin UI.
     */
    public function __construct(
        public string $currentVersion,
        public ?ReleaseMetadata $availableRelease,
        public PreflightReport $preflight,
        public bool $maintenanceActive,
        public array $recoverySteps,
    ) {
    }

    public function renderHtml(Escaper $escaper): SafeHtml
    {
        $parts = [
            '<section class="qa-admin-updater">',
            '<h1>System Updater</h1>',
            sprintf('<p class="qa-current-version">Current version: %s</p>', $escaper->html($this->currentVersion)),
        ];

        if ($this->availableRelease !== null) {
            $parts[] = sprintf(
                '<div class="qa-available-release"><h2>Available Release %s</h2><p class="qa-release-notes">%s</p></div>',
                $escaper->html($this->availableRelease->version),
                $escaper->html($this->availableRelease->releaseNotes),
            );
        } else {
            $parts[] = '<p class="qa-up-to-date">No newer signed release available.</p>';
        }

        $preflightLabel = $this->preflight->canInstall() ? 'Passed' : 'Blocked';
        $parts[] = sprintf('<p class="qa-preflight-status">Preflight: %s</p>', $escaper->html($preflightLabel));

        if ($this->maintenanceActive) {
            $parts[] = '<p class="qa-maintenance-active">Maintenance mode is currently active.</p>';
        }

        $parts[] = '<div class="qa-manual-upload"><h2>Manual Signed ZIP Fallback</h2><p>Upload a signed release ZIP and its signed metadata JSON.</p></div>';

        $parts[] = '<div class="qa-recovery-steps"><h2>Offline Recovery Steps</h2><ol>';
        foreach ($this->recoverySteps as $step) {
            $parts[] = sprintf('<li>%s</li>', $escaper->html($step));
        }
        $parts[] = '</ol></div>';
        $parts[] = '</section>';

        return SafeHtml::fromSanitized(implode("\n", $parts));
    }
}
