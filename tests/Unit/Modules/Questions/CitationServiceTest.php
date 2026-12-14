<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Questions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Questions\Citation;
use QuestionAnswer\Modules\Questions\CitationInput;
use QuestionAnswer\Modules\Questions\CitationRenderer;
use QuestionAnswer\Modules\Questions\CitationService;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Tests\Support\Content\InMemoryCitationStore;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;

#[CoversClass(CitationService::class)]
#[CoversClass(CitationInput::class)]
#[CoversClass(CitationRenderer::class)]
#[CoversClass(Citation::class)]
final class CitationServiceTest extends TestCase
{
    private InMemoryCitationStore $store;

    /**
     * @var list<ResourceChange>
     */
    private array $changes = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryCitationStore();
        $this->store->answer('a1', 'q1');
        $this->store->answer('a2', 'q1');
    }

    /**
     * @param list<string> $allowed
     */
    private function service(array $allowed = ['citation.attach', 'citation.verify', 'answer.canonical']): CitationService
    {
        $transactions = new class implements TransactionManager {
            public function run(callable $callback): mixed
            {
                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };

        $bus = new class ($this->changes) implements InvalidationBus {
            /**
             * @param list<ResourceChange> $changes
             */
            public function __construct(private array &$changes)
            {
            }

            public function publish(ResourceChange $change): void
            {
                $this->changes[] = $change;
            }
        };

        return new CitationService($this->store, new RecordingAuthorizer($allowed), $transactions, $bus);
    }

    private function actor(): Actor
    {
        return new Actor(userId: '7', state: Actor::STATE_AUTHENTICATED, roles: ['editor']);
    }

    private function input(
        string $url = 'https://example.com/docs',
        string $title = 'Documentation',
        string $date = '2026-01-15',
    ): CitationInput {
        return new CitationInput($url, $title, $date);
    }

    public function testACitationIsAttachedAndListed(): void
    {
        $service = $this->service();

        $citation = $service->attach($this->actor(), 'q1', $this->input());

        $listed = $service->forNode('q1');

        self::assertCount(1, $listed);
        self::assertSame($citation->url, $listed[0]->url);
        self::assertFalse($listed[0]->verified);
        self::assertCount(1, $this->changes);
    }

    public function testASecondCitationOfTheSameUrlIsRefused(): void
    {
        $service = $this->service();
        $service->attach($this->actor(), 'q1', $this->input());

        $this->expectException(QuestionRejected::class);

        $service->attach($this->actor(), 'q1', $this->input());
    }

    public function testTheSameUrlMayBeCitedOnAnotherNode(): void
    {
        $service = $this->service();
        $service->attach($this->actor(), 'q1', $this->input());
        $service->attach($this->actor(), 'q2', $this->input());

        self::assertCount(1, $service->forNode('q2'));
    }

    public function testAttachingIsAuthorised(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: ['citation.verify'])->attach($this->actor(), 'q1', $this->input());
    }

    public function testVerifyingMarksTheCitation(): void
    {
        $service = $this->service();
        $citation = $service->attach($this->actor(), 'q1', $this->input());

        $service->verify($this->actor(), $citation->id);

        self::assertTrue($service->forNode('q1')[0]->verified);
    }

    public function testVerifyingAUnknownCitationIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->verify($this->actor(), 'missing');
    }

    public function testAnHttpUrlIsAllowed(): void
    {
        $input = $this->input('http://example.com/');

        self::assertSame('http://example.com/', $input->url);
    }

    public function testNonHttpSchemesAreRefused(): void
    {
        foreach (['javascript:alert(1)', 'ftp://example.com/file', 'data:text/html,hi', 'file:///etc/passwd'] as $url) {
            $refused = false;

            try {
                new CitationInput($url, 'A title', '2026-01-15');
            } catch (QuestionRejected) {
                $refused = true;
            }

            self::assertTrue($refused, 'expected refusal for ' . $url);
        }
    }

    public function testARelativeUrlIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new CitationInput('/relative/path', 'A title', '2026-01-15');
    }

    public function testACredentialedUrlIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new CitationInput('https://user:pass@example.com/', 'A title', '2026-01-15');
    }

    public function testAnEmptyTitleIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new CitationInput('https://example.com/', '   ', '2026-01-15');
    }

    public function testAFutureAccessDateIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new CitationInput('https://example.com/', 'A title', '2999-01-01');
    }

    public function testANonsenseAccessDateIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        new CitationInput('https://example.com/', 'A title', '2026-02-30');
    }

    public function testCitationsRenderAsBlocks(): void
    {
        $citations = [
            new Citation('1', 'https://example.com/a', 'First', '2026-01-15', false),
            new Citation('2', 'https://example.com/b', 'Second', '2026-01-16', true),
        ];

        $blocks = (new CitationRenderer())->blocks($citations);

        self::assertCount(2, $blocks);
        self::assertSame('citation', $blocks[0]->type);
        self::assertSame('Unverified source', $blocks[0]->data['label']);
        self::assertSame('', $blocks[1]->data['label'], 'a verified citation carries no label');
        self::assertTrue($blocks[1]->data['verified']);
    }

    public function testCitationsFeedTheJsonLd(): void
    {
        $citations = [
            new Citation('1', 'https://example.com/a', 'First', '2026-01-15', false),
            new Citation('2', 'https://example.com/b', 'Second', '2026-01-16', true),
        ];

        $jsonLd = (new CitationRenderer())->jsonLd($citations);

        self::assertCount(2, $jsonLd);
        self::assertSame('https://example.com/a', $jsonLd[0]['url']);
        self::assertSame('Unverified source', $jsonLd[0]['creativeWorkStatus']);
        self::assertSame('verified', $jsonLd[1]['creativeWorkStatus']);
    }

    public function testAnEditorMarksTheCanonicalAnswer(): void
    {
        $service = $this->service();

        $service->markCanonical($this->actor(), 'q1', 'a1');

        self::assertSame('a1', $service->canonicalAnswer('q1'));
    }

    public function testReplacingTheCanonicalAnswerMovesIt(): void
    {
        $service = $this->service();
        $service->markCanonical($this->actor(), 'q1', 'a1');

        $service->markCanonical($this->actor(), 'q1', 'a2');

        self::assertSame('a2', $service->canonicalAnswer('q1'));
    }

    public function testAnAnswerFromAnotherQuestionCannotBeCanonical(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->markCanonical($this->actor(), 'q1', 'other');
    }

    public function testMarkingTheCanonicalAnswerIsAuthorised(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: ['citation.attach'])->markCanonical($this->actor(), 'q1', 'a1');
    }

    public function testClearingTheCanonicalAnswer(): void
    {
        $service = $this->service();
        $service->markCanonical($this->actor(), 'q1', 'a1');

        $service->clearCanonical($this->actor(), 'q1');

        self::assertNull($service->canonicalAnswer('q1'));
    }

    public function testClearingWithoutACanonicalAnswerIsRefused(): void
    {
        $this->expectException(QuestionRejected::class);

        $this->service()->clearCanonical($this->actor(), 'q1');
    }
}
