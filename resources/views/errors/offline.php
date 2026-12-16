<?php

declare(strict_types=1);

/**
 * Server-rendered accessible offline fallback view (UI-006).
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(),
 * $e->attr(), or $e->url(). Zero inline styles or scripts (SEC-C-03).
 *
 * @var \QuestionAnswer\Core\Rendering\ContextualEscaper $e
 * @var string $heading
 * @var string $message
 * @var string $retryLabel
 * @var string $retryUrl
 */
?>
<section class="qa-offline" aria-labelledby="offline-heading">
<h1 id="offline-heading"><?= $e->html($heading) ?></h1>
<p><?= $e->html($message) ?></p>
<p><a class="qa-button qa-button-primary" href="<?= $e->url($retryUrl) ?>"><?= $e->html($retryLabel) ?></a></p>
</section>
