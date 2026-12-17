<?php

declare(strict_types=1);

/**
 * Sample template for the `question.sidebar.badges` UI slot.
 *
 * @var string $badgeTitle
 */
$label = htmlspecialchars($badgeTitle ?? 'Helpful Contributor', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

return '<span class="qa-badge-pill">' . $label . '</span>';
