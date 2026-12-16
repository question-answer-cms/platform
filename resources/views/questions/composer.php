<?php

declare(strict_types=1);

/**
 * Server-rendered thread composer working without JavaScript and progressively enhanced (UI-003).
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(), $e->attr(),
 * or $e->url(). Zero inline scripts or styles (SEC-C-03).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $heading
 * @var string $actionUrl
 * @var string $csrfToken
 * @var string $parentId
 * @var string $nodeType
 * @var string $bodyLabel
 * @var string $bodyHint
 * @var string $bodyValue
 * @var string $submitLabel
 * @var list<string> $errors
 */
?>
<section class="qa-composer" aria-labelledby="qa-composer-heading">
<h2 id="qa-composer-heading"><?= $e->html($heading) ?></h2>
<?php if ($errors !== []) : ?>
<div class="qa-form-errors" role="alert">
<ul>
<?php foreach ($errors as $error) : ?>
<li><?= $e->html($error) ?></li>
<?php endforeach; ?>
</ul>
</div>
<?php endif; ?>
<form class="qa-composer-form" method="post" action="<?= $e->url($actionUrl) ?>" data-qa-composer="true">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<input type="hidden" name="parent_id" value="<?= $e->attr($parentId) ?>" data-composer-parent="true">
<input type="hidden" name="node_type" value="<?= $e->attr($nodeType) ?>">
<p class="qa-composer-target" data-composer-target="true" aria-live="polite"></p>
<label class="qa-composer-label" for="qa-composer-body"><?= $e->html($bodyLabel) ?></label>
<p id="qa-composer-hint" class="qa-composer-hint"><?= $e->html($bodyHint) ?></p>
<textarea id="qa-composer-body" class="qa-composer-textarea" name="body" rows="6" maxlength="20000" required aria-describedby="qa-composer-hint"<?php if ($errors !== []) : ?> aria-invalid="true"<?php endif; ?>><?= $e->html($bodyValue) ?></textarea>
<div class="qa-composer-footer">
<span class="qa-composer-counter" data-composer-counter="true" aria-live="off"></span>
<button class="qa-button qa-button-primary" type="submit"><?= $e->html($submitLabel) ?></button>
</div>
</form>
</section>
