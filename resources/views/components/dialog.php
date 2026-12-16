<?php

declare(strict_types=1);

/**
 * Accessible native <dialog> component supporting modal and mobile bottom-sheet variants (UI-005).
 *
 * Uses the native <dialog> element (opened via showModal() or declarative command="show-modal")
 * so the browser provides top-layer rendering, inert background, Esc dismissal, and focus return
 * without redundant role="dialog" or aria-modal attributes.
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(), $e->attr(),
 * or SafeHtml::toString(). Zero inline scripts or styles (SEC-C-03).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $dialogId
 * @var string $title
 * @var string $variant         One of "modal" or "sheet".
 * @var string $closedBy        One of "any", "closerequest", or "none".
 * @var \QuestionAnswer\Contracts\Rendering\SafeHtml $bodyHtml
 * @var string $cancelLabel
 * @var string|null $confirmLabel
 * @var string|null $confirmValue
 * @var bool $destructive
 */
?>
<?php
$variantClass = $variant === 'sheet' ? ' qa-dialog-sheet' : '';
$closedByAttr = in_array($closedBy, ['any', 'closerequest', 'none'], true) ? $closedBy : 'closerequest';
?>
<dialog id="<?= $e->attr($dialogId) ?>" class="qa-dialog<?= $e->attr($variantClass) ?>" aria-labelledby="<?= $e->attr($dialogId) ?>-title" closedby="<?= $e->attr($closedByAttr) ?>">
<div class="qa-dialog-surface">
<header class="qa-dialog-header">
<h1 id="<?= $e->attr($dialogId) ?>-title" class="qa-dialog-title"><?= $e->html($title) ?></h1>
<form method="dialog">
<button type="submit" class="qa-dialog-close" value="cancel" aria-label="<?= $e->attr($cancelLabel) ?>">&#215;</button>
</form>
</header>
<div class="qa-dialog-body" dir="auto">
<?= $bodyHtml->toString() ?>
</div>
<footer class="qa-dialog-footer">
<form method="dialog" class="qa-dialog-actions">
<button type="submit" class="qa-button qa-button-secondary" value="cancel" autofocus><?= $e->html($cancelLabel) ?></button>
<?php if (isset($confirmLabel) && $confirmLabel !== '') : ?>
<button type="submit" class="qa-button<?php if ($destructive) : ?> qa-button-danger<?php else : ?> qa-button-primary<?php endif; ?>" value="<?= $e->attr($confirmValue ?? 'confirm') ?>"><?= $e->html($confirmLabel) ?></button>
<?php endif; ?>
</form>
</footer>
</div>
</dialog>
