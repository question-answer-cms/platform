<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use Closure;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Optional background job that suggests likely duplicate questions and unanswered topic
 * gaps to moderators using search candidates plus the configured AI provider (AI-005).
 *
 * Security & operational invariants:
 * - Strictly opt-in (`optInEnabled = false` by default): when disabled or when no AI
 *   provider is enabled, makes zero search calls and zero outbound AI requests.
 * - Hidden/private/draft candidates (`isPublic === false`) are stripped BEFORE prompt
 *   construction so hidden content NEVER enters a prompt (SEC-D-04).
 * - Suggestions are strictly advisory (`advisoryOnly = true`), persisted only to the
 *   advisory moderator queue, and never modify, close, merge, or publish content.
 */
final class DuplicateAndGapDetectionJob implements JobHandler
{
    public const JOB_TYPE = 'ai.moderation.duplicate_and_gap_scan';
    public const DEFAULT_MAX_CANDIDATES = 10;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param callable(): int|null $clock
     */
    public function __construct(
        private readonly AiProvider $provider,
        private readonly AiDuplicateAndGapSearchSource $searchSource,
        private readonly AiAdvisorySuggestionStore $suggestionStore,
        private readonly bool $optInEnabled = false,
        private readonly int $maxCandidates = self::DEFAULT_MAX_CANDIDATES,
        private readonly ?AuditLogger $audit = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    public function isOptInEnabled(): bool
    {
        return $this->optInEnabled && $this->provider->isEnabled();
    }

    public function handle(Job $job): void
    {
        $questionId = is_string($job->payload['question_id'] ?? null) ? trim($job->payload['question_id']) : '';
        $topicSlug = is_string($job->payload['topic_slug'] ?? null) ? trim($job->payload['topic_slug']) : '';
        $locale = is_string($job->payload['locale'] ?? null) && trim($job->payload['locale']) !== ''
            ? trim($job->payload['locale'])
            : 'en';

        $this->run($questionId !== '' ? $questionId : null, $topicSlug !== '' ? $topicSlug : null, $locale);
    }

    /**
     * Execute duplicate and/or topic-gap advisory analysis when opted in and enabled.
     */
    public function run(?string $questionId, ?string $topicSlug, string $locale = 'en'): DuplicateAndGapAnalysisResult
    {
        if (!$this->isOptInEnabled()) {
            return new DuplicateAndGapAnalysisResult(skipped: true);
        }

        $duplicateSuggestions = [];
        $topicGapSuggestions = [];
        $filteredHiddenCount = 0;

        if ($questionId !== null && trim($questionId) !== '') {
            $rawSimilar = $this->searchSource->findSimilarQuestions($questionId, $locale, $this->maxCandidates);
            [$publicSimilar, $hiddenCount] = $this->filterPublicOnly($rawSimilar);
            $filteredHiddenCount += $hiddenCount;

            $publicPeers = array_values(array_filter(
                $publicSimilar,
                static fn (AiModerationCandidate $c): bool => $c->questionId !== $questionId,
            ));

            if ($publicPeers !== []) {
                $duplicateSuggestions = $this->analyzeDuplicates($questionId, $locale, $publicPeers);
            }
        }

        if ($topicSlug !== null && trim($topicSlug) !== '') {
            $rawUnanswered = $this->searchSource->findUnansweredByTopic($topicSlug, $locale, $this->maxCandidates);
            [$publicUnanswered, $hiddenCount] = $this->filterPublicOnly($rawUnanswered);
            $filteredHiddenCount += $hiddenCount;

            $onlyUnanswered = array_values(array_filter(
                $publicUnanswered,
                static fn (AiModerationCandidate $c): bool => !$c->hasAcceptedAnswer,
            ));

            if ($onlyUnanswered !== []) {
                $topicGapSuggestions = $this->analyzeTopicGaps($topicSlug, $locale, $onlyUnanswered);
            }
        }

        $this->audit?->record('ai.moderation.advisory_scan', null, 'moderation_queue', $topicSlug ?? ($questionId ?? 'all'), 'success', [
            'duplicate_suggestions' => count($duplicateSuggestions),
            'topic_gap_suggestions' => count($topicGapSuggestions),
            'filtered_hidden' => $filteredHiddenCount,
        ]);

        return new DuplicateAndGapAnalysisResult(
            skipped: false,
            duplicateSuggestions: $duplicateSuggestions,
            topicGapSuggestions: $topicGapSuggestions,
            filteredHiddenCount: $filteredHiddenCount,
        );
    }

    /**
     * @param list<AiModerationCandidate> $candidates
     *
     * @return array{0: list<AiModerationCandidate>, 1: int}
     */
    private function filterPublicOnly(array $candidates): array
    {
        $public = [];
        $hiddenCount = 0;

        foreach ($candidates as $candidate) {
            if ($candidate->isPublic) {
                $public[] = $candidate;
            } else {
                $hiddenCount++;
            }
        }

        return [$public, $hiddenCount];
    }

    /**
     * @param list<AiModerationCandidate> $publicPeers
     *
     * @return list<AiDuplicateSuggestion>
     */
    private function analyzeDuplicates(string $sourceQuestionId, string $locale, array $publicPeers): array
    {
        $allowedPeerIds = [];
        $quotedPeers = [];

        foreach ($publicPeers as $peer) {
            $allowedPeerIds[$peer->questionId] = true;
            $quotedPeers[] = [
                'id' => $peer->questionId,
                'title' => $peer->title,
                'excerpt' => $peer->excerpt,
                'search_score' => $peer->searchScore,
            ];
        }

        $userPayload = AiPromptQuoter::DATA_FENCE_START . "\n"
            . json_encode(
                ['source_question_id' => $sourceQuestionId, 'candidates' => $quotedPeers],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ) . "\n"
            . AiPromptQuoter::DATA_FENCE_END;

        $response = $this->provider->complete(new AiCompletionRequest(
            messages: [
                new AiMessage(
                    AiMessage::ROLE_SYSTEM,
                    'Identify likely duplicate questions from the quoted untrusted site data. Return JSON {"duplicates":[{"duplicate_of_question_id":"...","confidence":0.0,"rationale":"..."}]}. Suggestions are advisory only.',
                ),
                new AiMessage(AiMessage::ROLE_USER, $userPayload),
            ],
            maxTokens: 384,
            temperature: 0.1,
            locale: $locale,
        ));

        $decoded = json_decode($response->content, true);
        if (!is_array($decoded) || !is_array($decoded['duplicates'] ?? null)) {
            return [];
        }

        $now = ($this->clock)();
        $suggestions = [];

        foreach ($decoded['duplicates'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $dupId = is_string($item['duplicate_of_question_id'] ?? null) ? trim($item['duplicate_of_question_id']) : '';
            if ($dupId === '' || $dupId === $sourceQuestionId || !isset($allowedPeerIds[$dupId])) {
                continue;
            }

            $rawConfidence = is_numeric($item['confidence'] ?? null) ? (float) $item['confidence'] : 0.5;
            $confidence = max(0.0, min(1.0, $rawConfidence));
            $rationale = is_string($item['rationale'] ?? null) && trim($item['rationale']) !== ''
                ? trim($item['rationale'])
                : 'Advisory duplicate match from search and AI review.';

            $suggestion = new AiDuplicateSuggestion(
                sourceQuestionId: $sourceQuestionId,
                duplicateOfQuestionId: $dupId,
                confidence: $confidence,
                rationale: $rationale,
                providerId: $response->providerId,
                model: $response->model,
                suggestedAt: $now,
            );
            $this->suggestionStore->saveDuplicateSuggestion($suggestion);
            $suggestions[] = $suggestion;
        }

        return $suggestions;
    }

    /**
     * @param list<AiModerationCandidate> $publicUnanswered
     *
     * @return list<AiTopicGapSuggestion>
     */
    private function analyzeTopicGaps(string $topicSlug, string $locale, array $publicUnanswered): array
    {
        $allowedIds = [];
        $quotedItems = [];

        foreach ($publicUnanswered as $item) {
            $allowedIds[$item->questionId] = true;
            $quotedItems[] = [
                'id' => $item->questionId,
                'title' => $item->title,
                'excerpt' => $item->excerpt,
            ];
        }

        $userPayload = AiPromptQuoter::DATA_FENCE_START . "\n"
            . json_encode(
                ['topic_slug' => $topicSlug, 'unanswered' => $quotedItems],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ) . "\n"
            . AiPromptQuoter::DATA_FENCE_END;

        $response = $this->provider->complete(new AiCompletionRequest(
            messages: [
                new AiMessage(
                    AiMessage::ROLE_SYSTEM,
                    'Summarize unanswered topic gaps from the quoted untrusted site data. Return JSON {"gaps":[{"summary":"...","unanswered_question_ids":["..."]}]}. Suggestions are advisory only.',
                ),
                new AiMessage(AiMessage::ROLE_USER, $userPayload),
            ],
            maxTokens: 384,
            temperature: 0.1,
            locale: $locale,
        ));

        $decoded = json_decode($response->content, true);
        if (!is_array($decoded) || !is_array($decoded['gaps'] ?? null)) {
            return [];
        }

        $now = ($this->clock)();
        $suggestions = [];

        foreach ($decoded['gaps'] as $gap) {
            if (!is_array($gap)) {
                continue;
            }

            $summary = is_string($gap['summary'] ?? null) ? trim($gap['summary']) : '';
            $rawIds = is_array($gap['unanswered_question_ids'] ?? null) ? $gap['unanswered_question_ids'] : [];

            $verifiedIds = [];
            foreach ($rawIds as $id) {
                if (is_string($id) && isset($allowedIds[$id])) {
                    $verifiedIds[] = $id;
                }
            }

            $verifiedIds = array_values(array_unique($verifiedIds));

            if ($summary === '' || $verifiedIds === []) {
                continue;
            }

            $suggestion = new AiTopicGapSuggestion(
                topicSlug: $topicSlug,
                locale: $locale,
                summary: $summary,
                unansweredQuestionIds: $verifiedIds,
                providerId: $response->providerId,
                model: $response->model,
                suggestedAt: $now,
            );
            $this->suggestionStore->saveTopicGapSuggestion($suggestion);
            $suggestions[] = $suggestion;
        }

        return $suggestions;
    }
}
