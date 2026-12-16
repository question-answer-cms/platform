<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Modules\Search\SearchRelevanceScorer;

/**
 * Fixed relevance regression suite executed in CI on every pull request (SEARCH-003).
 *
 * Pins expected top-ranked results for a curated Q&A corpus so ranking changes cannot silently
 * degrade relevance or leak hidden content into public results.
 */
#[CoversClass(SearchRelevanceScorer::class)]
final class SearchRelevanceFixtureTest extends TestCase
{
    private SearchRelevanceScorer $scorer;

    protected function setUp(): void
    {
        $this->scorer = new SearchRelevanceScorer();
    }

    /**
     * @return list<array{id: string, type: string, title: string|null, bodyText: string, authorId: string, status: string, visibility: string, deletedAt?: string|null}>
     */
    private function corpus(): array
    {
        return [
            [
                'id' => '101',
                'type' => 'question',
                'title' => 'Configure WebAuthn passkeys on shared hosting',
                'bodyText' => 'Step-by-step guide to enabling passkeys and FIDO2 hardware keys over HTTPS.',
                'authorId' => '10',
                'status' => 'published',
                'visibility' => 'public',
            ],
            [
                'id' => '102',
                'type' => 'answer',
                'title' => null,
                'bodyText' => 'Remember that passkeys require a valid HTTPS relying party origin.',
                'authorId' => '11',
                'status' => 'published',
                'visibility' => 'public',
            ],
            [
                'id' => '103',
                'type' => 'question',
                'title' => 'SMTP STARTTLS port 587 timeout troubleshooting',
                'bodyText' => 'Outbound SMTP connections on port 587 fail when shared hosting blocks egress.',
                'authorId' => '10',
                'status' => 'published',
                'visibility' => 'public',
            ],
            [
                'id' => '104',
                'type' => 'question',
                'title' => 'Configuring DKIM signing for transactional mail',
                'bodyText' => 'Add a DNS TXT record and configure SMTP credentials in SecretBox.',
                'authorId' => '12',
                'status' => 'published',
                'visibility' => 'public',
            ],
            [
                'id' => '105',
                'type' => 'question',
                'title' => 'MariaDB and MySQL migration compatibility rules',
                'bodyText' => 'Keep migrations within the SQL subset shared by MySQL 8.4 and MariaDB 10.11.',
                'authorId' => '10',
                'status' => 'published',
                'visibility' => 'public',
            ],
            [
                'id' => '106',
                'type' => 'question',
                'title' => 'OPcache settings for compiled artifacts',
                'bodyText' => 'Set validate_timestamps=0 and atomic pointer swaps for compiled PHP artifacts.',
                'authorId' => '10',
                'status' => 'published',
                'visibility' => 'public',
            ],
            [
                'id' => '107',
                'type' => 'question',
                'title' => 'Secret passkeys private draft',
                'bodyText' => 'passkeys passkeys passkeys passkeys private draft should never appear to guests.',
                'authorId' => '99',
                'status' => 'draft',
                'visibility' => 'public',
            ],
            [
                'id' => '108',
                'type' => 'question',
                'title' => 'Moderated SMTP SMTP SMTP spam',
                'bodyText' => 'SMTP STARTTLS port 587 moderated content must never appear in public search.',
                'authorId' => '99',
                'status' => 'moderated',
                'visibility' => 'public',
            ],
            [
                'id' => '109',
                'type' => 'question',
                'title' => 'Private MariaDB migration notes',
                'bodyText' => 'MariaDB MySQL migration private internal note.',
                'authorId' => '99',
                'status' => 'published',
                'visibility' => 'private',
            ],
            [
                'id' => '110',
                'type' => 'question',
                'title' => 'Deleted OPcache article',
                'bodyText' => 'OPcache compiled artifacts deleted content.',
                'authorId' => '10',
                'status' => 'deleted',
                'visibility' => 'public',
                'deletedAt' => '2026-12-01 00:00:00',
            ],
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function relevanceCases(): iterable
    {
        yield 'title passkeys match outranks body-only answer and excludes draft' => ['WebAuthn passkeys', '101'];
        yield 'SMTP STARTTLS matches troubleshooting question and excludes moderated' => ['SMTP STARTTLS 587', '103'];
        yield 'DKIM query ranks DKIM guide first' => ['DKIM signing', '104'];
        yield 'MariaDB migration ranks public guide and excludes private note' => ['MariaDB migration', '105'];
        yield 'OPcache query ranks compiled artifacts guide and excludes deleted' => ['OPcache compiled', '106'];
    }

    #[DataProvider('relevanceCases')]
    public function testFixedRelevanceSetReturnsExpectedTopResultForAnonymousViewer(
        string $query,
        string $expectedTopId,
    ): void {
        $guest = Actor::anonymous();

        $ranked = $this->scorer->rank($guest, $query, $this->corpus());

        self::assertNotEmpty($ranked, sprintf('Query "%s" must return at least one result.', $query));
        self::assertSame($expectedTopId, $ranked[0]['id']);

        $ids = array_column($ranked, 'id');
        self::assertNotContains('107', $ids, 'draft must not leak to guest');
        self::assertNotContains('108', $ids, 'moderated content must not leak to guest');
        self::assertNotContains('109', $ids, 'private content must not leak to guest');
        self::assertNotContains('110', $ids, 'deleted content must not leak to guest');
    }

    public function testHiddenContentLeavesResultsImmediately(): void
    {
        $guest = Actor::anonymous();
        $corpus = $this->corpus();

        $before = array_column($this->scorer->rank($guest, 'WebAuthn passkeys', $corpus), 'id');
        self::assertSame('101', $before[0]);

        $updatedCorpus = array_map(
            static function (array $doc): array {
                if ($doc['id'] === '101') {
                    $doc['status'] = 'moderated';
                }

                return $doc;
            },
            $corpus
        );

        $after = array_column($this->scorer->rank($guest, 'WebAuthn passkeys', $updatedCorpus), 'id');
        self::assertNotContains('101', $after);
        self::assertSame(['102'], $after);
    }

    public function testAuthorStillFindsOwnPrivateAndDraftContent(): void
    {
        $owner = new Actor(userId: '99', state: Actor::STATE_AUTHENTICATED, roles: ['member']);

        $ranked = $this->scorer->rank($owner, 'passkeys', $this->corpus());
        $ids = array_column($ranked, 'id');

        self::assertSame('107', $ids[0], 'author can find their own high-scoring draft');
    }
}
