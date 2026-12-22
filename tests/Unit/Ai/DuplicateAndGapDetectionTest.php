<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Modules\Ai\AiCompletionRequest;
use QuestionAnswer\Modules\Ai\AiCompletionResponse;
use QuestionAnswer\Modules\Ai\AiDuplicateAndGapSearchSource;
use QuestionAnswer\Modules\Ai\AiModerationCandidate;
use QuestionAnswer\Modules\Ai\AiProvider;
use QuestionAnswer\Modules\Ai\AiUsage;
use QuestionAnswer\Modules\Ai\DuplicateAndGapDetectionJob;
use QuestionAnswer\Modules\Ai\InMemoryAiAdvisorySuggestionStore;
use QuestionAnswer\Modules\Ai\NullAiProvider;

/**
 * Positive and fail-closed negative tests for the optional duplicate and topic-gap
 * detection job, advisory-only behavior, opt-in gating, and hidden-content exclusion
 * (AI-005, SEC-D-04, SEC-J-01).
 */
final class DuplicateAndGapDetectionTest extends TestCase
{
    public function testOptInOffByDefaultSkipsWithoutCallingSearchOrProvider(): void
    {
        $searchCalls = 0;
        $searchSource = $this->createSearchSource([], [], $searchCalls);
        $capturedRequests = [];
        $provider = $this->createQueueProvider([], $capturedRequests);
        $store = new InMemoryAiAdvisorySuggestionStore();

        // Default optInEnabled = false.
        $job = new DuplicateAndGapDetectionJob($provider, $searchSource, $store);
        self::assertSame(DuplicateAndGapDetectionJob::JOB_TYPE, $job->supports());
        self::assertFalse($job->isOptInEnabled());

        $result = $job->run('q:42', 'smtp', 'en');
        self::assertTrue($result->skipped);
        self::assertSame([], $result->duplicateSuggestions);
        self::assertSame([], $result->topicGapSuggestions);

        // Even with optInEnabled = true, a disabled provider (NullAiProvider) skips cleanly.
        $disabledProviderJob = new DuplicateAndGapDetectionJob(
            new NullAiProvider(),
            $searchSource,
            $store,
            optInEnabled: true,
        );
        self::assertFalse($disabledProviderJob->isOptInEnabled());
        $disabledProviderJob->handle(new Job(DuplicateAndGapDetectionJob::JOB_TYPE, [
            'question_id' => 'q:42',
            'topic_slug' => 'smtp',
            'locale' => 'en',
        ]));

        self::assertSame(0, $searchCalls);
        self::assertSame([], $capturedRequests);
        self::assertSame([], $store->listDuplicateSuggestions());
        self::assertSame([], $store->listTopicGapSuggestions());
    }

    public function testOptedInJobProducesAdvisorySuggestionsAndNeverSendsHiddenContentToPrompts(): void
    {
        $searchCalls = 0;
        $similarCandidates = [
            new AiModerationCandidate('q:10', 'Configure STARTTLS on port 587', 'Public guide excerpt', 'smtp', 'en', isPublic: true, hasAcceptedAnswer: true, searchScore: 0.91),
            new AiModerationCandidate('q:hidden-1', 'HIDDEN_MODERATION_NOTE_XYZ', 'Secret moderated body', 'smtp', 'en', isPublic: false, hasAcceptedAnswer: false, searchScore: 0.99),
        ];
        $unansweredCandidates = [
            new AiModerationCandidate('q:77', 'DKIM key rotation steps', 'How to rotate DKIM keys?', 'smtp', 'en', isPublic: true, hasAcceptedAnswer: false, searchScore: 0.8),
            new AiModerationCandidate('q:hidden-2', 'PRIVATE_DRAFT_SECRET_999', 'Unpublished internal draft', 'smtp', 'en', isPublic: false, hasAcceptedAnswer: false, searchScore: 0.95),
            new AiModerationCandidate('q:answered-1', 'Already answered', 'Done', 'smtp', 'en', isPublic: true, hasAcceptedAnswer: true, searchScore: 0.7),
        ];

        $searchSource = $this->createSearchSource($similarCandidates, $unansweredCandidates, $searchCalls);
        $capturedRequests = [];

        // Even if the model tries to return a hidden ID or fabricated ID alongside valid public IDs,
        // only verified public candidate IDs are accepted into advisory suggestions.
        $provider = $this->createQueueProvider(
            [
                new AiCompletionResponse(
                    json_encode([
                        'duplicates' => [
                            ['duplicate_of_question_id' => 'q:10', 'confidence' => 0.88, 'rationale' => 'Both ask about port 587 STARTTLS.'],
                            ['duplicate_of_question_id' => 'q:hidden-1', 'confidence' => 0.99, 'rationale' => 'Should be rejected.'],
                            ['duplicate_of_question_id' => 'q:fabricated', 'confidence' => 0.95, 'rationale' => 'Should be rejected.'],
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'openai-main',
                    'gpt-test',
                    new AiUsage(60, 30, 90),
                ),
                new AiCompletionResponse(
                    json_encode([
                        'gaps' => [
                            [
                                'summary' => 'Missing walkthrough for DKIM key rotation.',
                                'unanswered_question_ids' => ['q:77', 'q:hidden-2', 'q:unknown'],
                            ],
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'openai-main',
                    'gpt-test',
                    new AiUsage(55, 25, 80),
                ),
            ],
            $capturedRequests,
        );

        $store = new InMemoryAiAdvisorySuggestionStore();
        $job = new DuplicateAndGapDetectionJob(
            provider: $provider,
            searchSource: $searchSource,
            suggestionStore: $store,
            optInEnabled: true,
            clock: static fn (): int => 1797710000,
        );

        $result = $job->run('q:42', 'smtp', 'en');

        self::assertFalse($result->skipped);
        self::assertSame(2, $result->filteredHiddenCount);
        self::assertSame(2, $searchCalls);
        self::assertCount(2, $capturedRequests);

        // Hidden content MUST NEVER appear in any prompt sent to the model (SEC-D-04).
        foreach ($capturedRequests as $request) {
            foreach ($request->messages as $message) {
                self::assertStringNotContainsString('q:hidden-1', $message->content);
                self::assertStringNotContainsString('HIDDEN_MODERATION_NOTE_XYZ', $message->content);
                self::assertStringNotContainsString('Secret moderated body', $message->content);
                self::assertStringNotContainsString('q:hidden-2', $message->content);
                self::assertStringNotContainsString('PRIVATE_DRAFT_SECRET_999', $message->content);
                self::assertStringNotContainsString('Unpublished internal draft', $message->content);
            }
        }

        // Only verified public advisory duplicate suggestion is stored.
        self::assertCount(1, $result->duplicateSuggestions);
        $dup = $result->duplicateSuggestions[0];
        self::assertTrue($dup->advisoryOnly);
        self::assertSame('q:42', $dup->sourceQuestionId);
        self::assertSame('q:10', $dup->duplicateOfQuestionId);
        self::assertSame(0.88, $dup->confidence);
        self::assertSame(1797710000, $dup->suggestedAt);

        // Only verified public unanswered question ID is stored in the advisory topic gap.
        self::assertCount(1, $result->topicGapSuggestions);
        $gap = $result->topicGapSuggestions[0];
        self::assertTrue($gap->advisoryOnly);
        self::assertSame('smtp', $gap->topicSlug);
        self::assertSame(['q:77'], $gap->unansweredQuestionIds);
        self::assertSame('Missing walkthrough for DKIM key rotation.', $gap->summary);

        // Store holds the exact advisory items.
        self::assertCount(1, $store->listDuplicateSuggestions());
        self::assertCount(1, $store->listTopicGapSuggestions());
    }

    /**
     * @param list<AiModerationCandidate> $similar
     * @param list<AiModerationCandidate> $unanswered
     */
    private function createSearchSource(array $similar, array $unanswered, int &$callCount): AiDuplicateAndGapSearchSource
    {
        return new class ($similar, $unanswered, $callCount) implements AiDuplicateAndGapSearchSource {
            /**
             * @param list<AiModerationCandidate> $similar
             * @param list<AiModerationCandidate> $unanswered
             */
            public function __construct(
                private readonly array $similar,
                private readonly array $unanswered,
                private int &$callCount,
            ) {
            }

            public function findSimilarQuestions(string $questionId, string $locale, int $limit): array
            {
                $this->callCount++;

                return array_slice($this->similar, 0, $limit);
            }

            public function findUnansweredByTopic(string $topicSlug, string $locale, int $limit): array
            {
                $this->callCount++;

                return array_slice($this->unanswered, 0, $limit);
            }
        };
    }

    /**
     * @param list<AiCompletionResponse> $responses
     * @param list<AiCompletionRequest>  $capturedRequests
     */
    private function createQueueProvider(array $responses, array &$capturedRequests): AiProvider
    {
        return new class ($responses, $capturedRequests) implements AiProvider {
            private int $index = 0;

            /**
             * @param list<AiCompletionResponse> $responses
             * @param list<AiCompletionRequest>  $capturedRequests
             */
            public function __construct(
                private readonly array $responses,
                private array &$capturedRequests,
            ) {
            }

            public function providerId(): string
            {
                return 'openai-main';
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function complete(AiCompletionRequest $request): AiCompletionResponse
            {
                $this->capturedRequests[] = $request;
                $response = $this->responses[$this->index] ?? new AiCompletionResponse('{}', 'openai-main', 'gpt-test');
                $this->index++;

                return $response;
            }
        };
    }
}
