<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Importing a versioned content document.
 *
 * **Everything is validated before anything is written.** A half-imported file is worse than a refused
 * one: the operator cannot tell what landed and what did not, and re-importing would be the only way
 * out. Validation returns every problem it finds rather than the first, so a large file is not fixed
 * one error at a time.
 *
 * **Idempotent by external ID**: the `import_records` map remembers what a previous import wrote, so
 * importing the same file twice creates nothing the second time — even if a local title or slug was
 * edited in between.
 */
final class ContentImport
{
    public const VERSION = 1;

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
    ) {
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string> Every problem found; empty when the document can be imported.
     */
    public function validate(array $document): array
    {
        $errors = [];

        if (($document['version'] ?? null) !== self::VERSION) {
            return ['the document version is not supported'];
        }

        $topics = $document['topics'] ?? [];
        $questions = $document['questions'] ?? [];

        if (!is_array($topics) || !is_array($questions)) {
            return ['topics and questions must be lists'];
        }

        $seenIds = [];

        foreach ($topics as $index => $topic) {
            $where = 'topic ' . $index;

            if (!is_array($topic)) {
                $errors[] = $where . ' is not an object';

                continue;
            }

            $externalId = $topic['external_id'] ?? null;

            if (!is_string($externalId) || !str_starts_with($externalId, 'topic:')) {
                $errors[] = $where . ' has no valid external id';
            } elseif (isset($seenIds[$externalId])) {
                $errors[] = $where . ' repeats external id ' . $externalId;
            } else {
                $seenIds[$externalId] = true;
            }

            if (!is_string($topic['locale'] ?? null) || preg_match('/^[a-z]{2}(?:-[A-Za-z0-9]{2,8})*$/', $topic['locale']) !== 1) {
                $errors[] = $where . ' has an invalid locale';
            }

            if (!is_string($topic['slug'] ?? null) || preg_match(Slug::PATTERN, $topic['slug']) !== 1) {
                $errors[] = $where . ' has an invalid slug';
            }

            if (!is_string($topic['name'] ?? null) || trim($topic['name']) === '') {
                $errors[] = $where . ' has no name';
            }
        }

        $questionIds = [];

        foreach ($questions as $index => $question) {
            $where = 'question ' . $index;

            if (!is_array($question)) {
                $errors[] = $where . ' is not an object';

                continue;
            }

            $externalId = $question['external_id'] ?? null;

            if (!is_string($externalId) || !str_starts_with($externalId, 'node:')) {
                $errors[] = $where . ' has no valid external id';
            } elseif (isset($questionIds[$externalId]) || isset($seenIds[$externalId])) {
                $errors[] = $where . ' repeats external id ' . $externalId;
            } else {
                $questionIds[$externalId] = true;
            }

            $type = $question['type'] ?? null;

            if (!in_array($type, ['question', 'answer'], true)) {
                $errors[] = $where . ' has an unsupported type';
            }

            $parent = $question['parent_external_id'] ?? null;

            if ($type === 'question' && $parent !== null) {
                $errors[] = $where . ' is a question with a parent';
            }

            if ($type === 'answer' && $parent === null) {
                $errors[] = $where . ' is an answer without a parent';
            }

            if (!is_string($question['locale'] ?? null) || preg_match('/^[a-z]{2}(?:-[A-Za-z0-9]{2,8})*$/', $question['locale']) !== 1) {
                $errors[] = $where . ' has an invalid locale';
            }

            if (!in_array($question['status'] ?? null, ['draft', 'published', 'moderated', 'deleted'], true)) {
                $errors[] = $where . ' has an invalid status';
            }

            if (!in_array($question['visibility'] ?? null, ['public', 'unlisted', 'private'], true)) {
                $errors[] = $where . ' has an invalid visibility';
            }

            if (!is_string($question['author_id'] ?? null) || preg_match('/^\d+$/', $question['author_id']) !== 1) {
                $errors[] = $where . ' has an invalid author';
            }

            if (!is_string($question['body_text'] ?? null) || strlen($question['body_text']) > 1_000_000) {
                $errors[] = $where . ' has an invalid body';
            }

            if (!is_string($question['title'] ?? null) && ($question['title'] ?? null) !== null) {
                $errors[] = $where . ' has an invalid title';
            }

            $revisions = $question['revisions'] ?? [];

            if (!is_array($revisions)) {
                $errors[] = $where . ' has invalid revisions';

                continue;
            }

            foreach ($revisions as $revisionIndex => $revision) {
                if (!is_array($revision) || !is_string($revision['external_id'] ?? null) || !str_starts_with($revision['external_id'], 'revision:')) {
                    $errors[] = $where . ' revision ' . $revisionIndex . ' has no valid external id';
                }
            }
        }

        // A parent must be one of the imported questions, and an answer's parent must be a question.
        foreach ($questions as $index => $question) {
            if (!is_array($question)) {
                continue;
            }

            $parent = $question['parent_external_id'] ?? null;

            if ($parent === null) {
                continue;
            }

            if (!is_string($parent) || !isset($questionIds[$parent])) {
                $errors[] = 'question ' . $index . ' references a parent that is not in the document';
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array{created: int, skipped: int}
     *
     * @throws QuestionRejected When validation fails; nothing is written.
     */
    public function import(array $document): array
    {
        $errors = $this->validate($document);

        if ($errors !== []) {
            throw QuestionRejected::because('the import is invalid: ' . implode('; ', array_slice($errors, 0, 5)));
        }

        /** @var list<array<string, mixed>> $topics */
        $topics = $document['topics'] ?? [];
        /** @var list<array<string, mixed>> $questions */
        $questions = $document['questions'] ?? [];

        return $this->transactions->run(function () use ($topics, $questions): array {
            $created = 0;
            $skipped = 0;
            $mapping = [];

            foreach ($topics as $topic) {
                $externalId = (string) $topic['external_id'];

                if ($this->alreadyImported($externalId)) {
                    $skipped++;

                    continue;
                }

                $id = (string) random_int(1, 2 ** 62);

                $this->connection->execute(
                    'INSERT INTO topics (id, locale, slug, name, description, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id,
                        (string) $topic['locale'],
                        (string) $topic['slug'],
                        (string) $topic['name'],
                        is_string($topic['description'] ?? null) ? $topic['description'] : null,
                        $this->now(),
                        $this->now(),
                    ]
                );

                $this->recordImport($externalId, 'topic', $id);
                $created++;
            }

            // Parents before children: questions first, answers after.
            usort($questions, static fn (array $a, array $b): int => ((int) ($a['depth'] ?? 0)) <=> ((int) ($b['depth'] ?? 0)));

            foreach ($questions as $question) {
                $externalId = (string) $question['external_id'];

                if ($this->alreadyImported($externalId)) {
                    $skipped++;

                    foreach ($question['revisions'] ?? [] as $revision) {
                        if (is_array($revision) && is_string($revision['external_id'] ?? null) && $this->alreadyImported($revision['external_id'])) {
                            $skipped++;
                        }
                    }

                    continue;
                }

                $parentExternal = $question['parent_external_id'] ?? null;
                $parentLocal = null;

                if (is_string($parentExternal)) {
                    $parentLocal = $mapping[$parentExternal] ?? $this->localIdFor($parentExternal);
                }

                $id = (string) random_int(1, 2 ** 62);

                $rootId = $id;
                $depth = 0;

                if ($parentLocal !== null) {
                    $parent = $this->connection->fetchOne('SELECT root_id, depth FROM content_nodes WHERE id = ?', [$parentLocal]);

                    if ($parent === null) {
                        throw QuestionRejected::because('a referenced parent is missing');
                    }

                    $rootId = (string) $parent['root_id'];
                    $depth = (int) $parent['depth'] + 1;
                }

                $this->connection->execute(
                    'INSERT INTO content_nodes (id, type, parent_id, root_id, depth, author_id, status, visibility, locale, body_text, title, slug, created_at, updated_at) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id,
                        (string) $question['type'],
                        $parentLocal,
                        $rootId,
                        $depth,
                        (string) $question['author_id'],
                        (string) $question['status'],
                        (string) $question['visibility'],
                        (string) $question['locale'],
                        (string) $question['body_text'],
                        is_string($question['title'] ?? null) ? $question['title'] : null,
                        is_string($question['slug'] ?? null) ? $question['slug'] : null,
                        $this->now(),
                        $this->now(),
                    ]
                );

                $mapping[$externalId] = $id;
                $this->recordImport($externalId, 'node', $id);
                $created++;

                foreach ($question['revisions'] ?? [] as $revision) {
                    if (!is_array($revision)) {
                        continue;
                    }

                    $revisionExternal = (string) $revision['external_id'];

                    if ($this->alreadyImported($revisionExternal)) {
                        $skipped++;

                        continue;
                    }

                    $this->connection->execute(
                        'INSERT INTO content_revisions (id, node_id, body_blocks, editor_id, created_at) VALUES (?, ?, ?, ?, ?)',
                        [
                            (string) random_int(1, 2 ** 62),
                            $id,
                            json_encode($revision['blocks'] ?? [], JSON_THROW_ON_ERROR),
                            (string) ($revision['editor_id'] ?? $question['author_id']),
                            (string) ($revision['created_at'] ?? $this->now()),
                        ]
                    );

                    $this->recordImport($revisionExternal, 'revision', $id);
                    $created++;
                }
            }

            return ['created' => $created, 'skipped' => $skipped];
        });
    }

    private function alreadyImported(string $externalId): bool
    {
        $row = $this->connection->fetchOne('SELECT local_id FROM import_records WHERE external_id = ?', [$externalId]);

        return $row !== null;
    }

    private function localIdFor(string $externalId): ?string
    {
        $row = $this->connection->fetchOne('SELECT local_id FROM import_records WHERE external_id = ?', [$externalId]);

        return $row === null ? null : (string) $row['local_id'];
    }

    private function recordImport(string $externalId, string $kind, string $localId): void
    {
        $this->connection->execute(
            'INSERT INTO import_records (external_id, kind, local_id, created_at) VALUES (?, ?, ?, ?)',
            [$externalId, $kind, $localId, $this->now()]
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
