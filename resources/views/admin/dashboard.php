<?php

declare(strict_types=1);

/**
 * Admin dashboard partial rendered inside layouts/app.php (ADMIN-001).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $heading
 * @var \QuestionAnswer\Modules\Admin\DashboardMetrics $metrics
 */
?>
<section aria-labelledby="admin-dashboard-heading">
<h1 id="admin-dashboard-heading"><?= $e->html($heading) ?></h1>
<section aria-labelledby="admin-content-counts">
<h2 id="admin-content-counts">Content counts</h2>
<dl>
<dt>Published questions</dt>
<dd><?= $e->html((string) $metrics->publishedQuestions) ?></dd>
<dt>Published answers</dt>
<dd><?= $e->html((string) $metrics->publishedAnswers) ?></dd>
<dt>Drafts</dt>
<dd><?= $e->html((string) $metrics->draftNodes) ?></dd>
</dl>
</section>
<section aria-labelledby="admin-queue-health">
<h2 id="admin-queue-health">Queue health</h2>
<dl>
<dt>Status</dt>
<dd data-queue-health="<?= $e->attr($metrics->queueHealth) ?>"><?= $e->html($metrics->queueHealth) ?></dd>
<dt>Pending jobs</dt>
<dd><?= $e->html((string) $metrics->pendingJobs) ?></dd>
<dt>Failed jobs</dt>
<dd><?= $e->html((string) $metrics->failedJobs) ?></dd>
</dl>
</section>
<section aria-labelledby="admin-pending-moderation">
<h2 id="admin-pending-moderation">Pending moderation</h2>
<p><?= $e->html((string) $metrics->pendingModeration) ?> items awaiting review</p>
</section>
</section>
