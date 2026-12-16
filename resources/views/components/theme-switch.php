<?php

declare(strict_types=1);

/**
 * Accessible three-state theme switch (System, Light, Dark) (UI-005).
 *
 * Cached HTML always renders the same neutral server markup; client-side JS applies
 * the chosen theme immediately without reloading or altering cached HTML.
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html() or $e->attr().
 * Zero inline scripts or styles (SEC-C-03).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $groupLabel
 * @var string $systemLabel
 * @var string $lightLabel
 * @var string $darkLabel
 */
?>
<div class="qa-theme-switch" role="group" aria-label="<?= $e->attr($groupLabel) ?>" data-qa-theme-switch="true">
<button type="button" class="qa-theme-option" data-theme-choice="system" aria-pressed="true"><?= $e->html($systemLabel) ?></button>
<button type="button" class="qa-theme-option" data-theme-choice="light" aria-pressed="false"><?= $e->html($lightLabel) ?></button>
<button type="button" class="qa-theme-option" data-theme-choice="dark" aria-pressed="false"><?= $e->html($darkLabel) ?></button>
</div>
