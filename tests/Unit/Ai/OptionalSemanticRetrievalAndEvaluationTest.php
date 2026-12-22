<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ai;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Modules\Ai\AiEmbeddingProvider;
use QuestionAnswer\Modules\Ai\DatabaseEmbeddingStore;
use QuestionAnswer\Modules\Ai\OptionalSemanticRetriever;
use QuestionAnswer\Modules\Ai\SemanticIndexDocument;
use QuestionAnswer\Modules\Ai\SemanticIndexRebuildJob;

/**
 * Positive and fail-closed negative tests for optional database-backed semantic retrieval,
 * bounded rebuild batches, default-off behavior, hidden-content exclusion, and SEARCH-003
 * relevance evaluation (AI-006, SEC-D-04, SEC-J-01).
 */
final class OptionalSemanticRetrievalAndEvaluationTest extends TestCase
{
    public function testSemanticRetrievalAndRebuildJobAreOffByDefaultWithZeroCalls(): void
    {
        $embedCalls = 0;
        $dbQueries = 0;
        $provider = $this->createDeterministicEmbeddingProvider($embedCalls);
        $store = new DatabaseEmbeddingStore($this->createInMemorySqlConnection($dbQueries));

        $retriever = new OptionalSemanticRetriever($provider, $store);
        $rebuildJob = new SemanticIndexRebuildJob($provider, $store);

        self::assertFalse($retriever->isEnabled());
        self::assertFalse($rebuildJob->isEnabled());

        $batchResult = $rebuildJob->runBatch($this->search003Corpus());
        self::assertTrue($batchResult->skipped);
        self::assertSame(0, $batchResult->processedCount);

        self::assertSame([], $retriever->search('WebAuthn passkeys', 'en', 5));
        self::assertSame(0, $embedCalls);
        self::assertSame(0, $dbQueries);
    }

    public function testBoundedRebuildJobIndexesDatabaseEmbeddingsAndEvaluatesAgainstSearch003Set(): void
    {
        $embedCalls = 0;
        $dbQueries = 0;
        $provider = $this->createDeterministicEmbeddingProvider($embedCalls);
        $store = new DatabaseEmbeddingStore($this->createInMemorySqlConnection($dbQueries));

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ai_embeddings', DatabaseEmbeddingStore::schemaSql());

        $corpus = $this->search003Corpus(); // 6 public SEARCH-003 docs + 1 hidden draft (107)
        $rebuildJob = new SemanticIndexRebuildJob(
            embeddingProvider: $provider,
            store: $store,
            enabled: true,
            maxBatchSize: 3,
            clock: static fn (): int => 1797720000,
        );

        self::assertTrue($rebuildJob->isEnabled());
        self::assertSame(3, $rebuildJob->maxBatchSize());

        // Batch 1: processes strictly at most maxBatchSize (3).
        $b1 = $rebuildJob->runBatch($corpus, offset: 0);
        self::assertFalse($b1->skipped);
        self::assertSame(3, $b1->processedCount);
        self::assertSame(0, $b1->skippedHiddenCount);
        self::assertSame(4, $b1->remainingCount);
        self::assertTrue($b1->hasMore);

        // Batch 2: next 3 public docs.
        $b2 = $rebuildJob->runBatch($corpus, offset: 3);
        self::assertSame(3, $b2->processedCount);
        self::assertSame(0, $b2->skippedHiddenCount);
        self::assertSame(1, $b2->remainingCount);
        self::assertTrue($b2->hasMore);

        // Batch 3: remaining item is hidden doc 107 -> never embedded, skippedHiddenCount = 1.
        $b3 = $rebuildJob->runBatch($corpus, offset: 6);
        self::assertSame(0, $b3->processedCount);
        self::assertSame(1, $b3->skippedHiddenCount);
        self::assertSame(0, $b3->remainingCount);
        self::assertFalse($b3->hasMore);

        // Only the 6 public documents are stored in the database.
        self::assertSame(6, $store->countByLocale('en'));
        self::assertSame(6, $embedCalls);

        // Evaluate against the SEARCH-003 fixed relevance set.
        $retriever = new OptionalSemanticRetriever($provider, $store, enabled: true);
        self::assertTrue($retriever->isEnabled());

        $evaluation = $retriever->evaluateRelevance([
            ['query' => 'WebAuthn passkeys FIDO2 shared hosting', 'expectedTopId' => '101'],
            ['query' => 'SMTP STARTTLS port 587 timeout', 'expectedTopId' => '103'],
            ['query' => 'DKIM signing transactional mail SecretBox', 'expectedTopId' => '104'],
            ['query' => 'MariaDB MySQL migration compatibility', 'expectedTopId' => '105'],
            ['query' => 'OPcache compiled artifacts validate_timestamps', 'expectedTopId' => '106'],
        ], topK: 3);

        self::assertSame(5, $evaluation['total']);
        self::assertSame(5, $evaluation['top1_hits']);
        self::assertSame(1.0, $evaluation['top1_accuracy']);
        self::assertSame(1.0, $evaluation['topk_recall']);

        // Hidden draft 107 must never surface even when querying its exact secret words.
        $hiddenProbe = $retriever->search('HIDDEN_SECRET_PASSKEY_DRAFT', 'en', 10);
        foreach ($hiddenProbe as $hit) {
            self::assertNotSame('107', $hit->contentId);
        }
    }

    public function testRebuildJobRejectsUnboundedOrZeroBatchSize(): void
    {
        $embedCalls = 0;
        $dbQueries = 0;
        $provider = $this->createDeterministicEmbeddingProvider($embedCalls);
        $store = new DatabaseEmbeddingStore($this->createInMemorySqlConnection($dbQueries));

        foreach ([0, -1, 201] as $invalidSize) {
            try {
                new SemanticIndexRebuildJob($provider, $store, enabled: true, maxBatchSize: $invalidSize);
                self::fail("Batch size {$invalidSize} must be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Curated SEARCH-003 relevance corpus plus one hidden draft (107).
     *
     * @return list<SemanticIndexDocument>
     */
    private function search003Corpus(): array
    {
        return [
            new SemanticIndexDocument(
                '101',
                'en',
                'Configure WebAuthn passkeys on shared hosting',
                'Step-by-step guide to enabling passkeys and FIDO2 hardware keys over HTTPS.',
                isPublic: true,
            ),
            new SemanticIndexDocument(
                '102',
                'en',
                '',
                'Remember that passkeys require a valid HTTPS relying party origin.',
                isPublic: true,
            ),
            new SemanticIndexDocument(
                '103',
                'en',
                'SMTP STARTTLS port 587 timeout troubleshooting',
                'Outbound SMTP connections on port 587 fail when shared hosting blocks egress.',
                isPublic: true,
            ),
            new SemanticIndexDocument(
                '104',
                'en',
                'Configuring DKIM signing for transactional mail',
                'Add a DNS TXT record and configure SMTP credentials in SecretBox.',
                isPublic: true,
            ),
            new SemanticIndexDocument(
                '105',
                'en',
                'MariaDB and MySQL migration compatibility rules',
                'Keep migrations within the SQL subset shared by MySQL 8.4 and MariaDB 10.11.',
                isPublic: true,
            ),
            new SemanticIndexDocument(
                '106',
                'en',
                'OPcache settings for compiled artifacts',
                'Set validate_timestamps=0 and atomic pointer swaps for compiled PHP artifacts.',
                isPublic: true,
            ),
            new SemanticIndexDocument(
                '107',
                'en',
                'HIDDEN_SECRET_PASSKEY_DRAFT',
                'Private unpublished moderation draft that must never be indexed.',
                isPublic: false,
            ),
        ];
    }

    /**
     * Deterministic vocabulary-projection embedding provider for reproducible CI tests.
     */
    private function createDeterministicEmbeddingProvider(int &$callCount): AiEmbeddingProvider
    {
        return new class ($callCount) implements AiEmbeddingProvider {
            /**
             * @var list<string>
             */
            private const VOCAB = [
                'webauthn',
                'passkeys',
                'fido2',
                'https',
                'smtp',
                'starttls',
                '587',
                'timeout',
                'dkim',
                'transactional',
                'secretbox',
                'mariadb',
                'mysql',
                'migration',
                'opcache',
                'compiled',
                'artifacts',
                'validate_timestamps',
            ];

            public function __construct(private int &$callCount)
            {
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function modelId(): string
            {
                return 'test-embed-v1';
            }

            public function embed(string $text): array
            {
                $this->callCount++;
                $lower = strtolower($text);
                $vector = [];

                foreach (self::VOCAB as $term) {
                    $vector[] = (float) substr_count($lower, $term);
                }

                return $vector;
            }
        };
    }

    /**
     * Lightweight parameterized `Connection` double backing `DatabaseEmbeddingStore`.
     */
    private function createInMemorySqlConnection(int &$queryCount): Connection
    {
        return new class ($queryCount) implements Connection {
            /**
             * @var array<string, array<string, mixed>>
             */
            private array $rows = [];

            public function __construct(private int &$queryCount)
            {
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                $this->queryCount++;
                $locale = (string) ($params['locale'] ?? '');
                $matched = [];

                foreach ($this->rows as $row) {
                    if ($row['locale'] === $locale) {
                        $matched[] = $row;
                    }
                }

                usort(
                    $matched,
                    static fn (array $a, array $b): int => strcmp((string) $a['content_id'], (string) $b['content_id']),
                );

                return $matched;
            }

            public function fetchOne(string $sql, array $params = []): array
            {
                $this->queryCount++;
                $locale = (string) ($params['locale'] ?? '');
                $count = 0;

                foreach ($this->rows as $row) {
                    if ($row['locale'] === $locale) {
                        $count++;
                    }
                }

                return ['cnt' => $count];
            }

            public function execute(string $sql, array $params = []): int
            {
                $this->queryCount++;

                if (str_starts_with($sql, 'DELETE')) {
                    $contentId = (string) ($params['content_id'] ?? '');
                    $locale = isset($params['locale']) ? (string) $params['locale'] : null;
                    $removed = 0;

                    foreach (array_keys($this->rows) as $key) {
                        $row = $this->rows[$key];
                        if ($row['content_id'] === $contentId && ($locale === null || $row['locale'] === $locale)) {
                            unset($this->rows[$key]);
                            $removed++;
                        }
                    }

                    return $removed;
                }

                if (str_starts_with($sql, 'INSERT')) {
                    $key = (string) $params['content_id'] . '|' . (string) $params['locale'];
                    $this->rows[$key] = [
                        'content_id' => (string) $params['content_id'],
                        'locale' => (string) $params['locale'],
                        'model' => (string) $params['model'],
                        'vector_json' => (string) $params['vector_json'],
                        'content_hash' => (string) $params['content_hash'],
                        'updated_at' => (int) $params['updated_at'],
                    ];

                    return 1;
                }

                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };
    }
}
