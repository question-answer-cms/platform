<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Deterministic keyset paginator and filter engine for /api/v1 list endpoints (API-003).
 *
 * Orders records by (created_at DESC, id DESC) so inserting newer items never shifts or
 * duplicates subsequent cursor pages.
 */
final class CursorPaginator
{
    /**
     * Filter and paginate a collection of resource arrays using keyset cursor semantics.
     *
     * Each item must expose string `id` and string `created_at` (ISO-8601 UTC).
     *
     * @param list<array<string, mixed>> $items
     */
    public function paginate(array $items, ListQueryParameters $params): CursorPage
    {
        $filtered = [];

        foreach ($items as $item) {
            if (!$this->matchesFilters($item, $params)) {
                continue;
            }

            $filtered[] = $item;
        }

        usort($filtered, static function (array $a, array $b): int {
            $sortA = is_string($a['created_at'] ?? null) ? $a['created_at'] : '';
            $sortB = is_string($b['created_at'] ?? null) ? $b['created_at'] : '';
            $cmp = strcmp($sortB, $sortA);

            if ($cmp !== 0) {
                return $cmp;
            }

            $idA = is_string($a['id'] ?? null) ? $a['id'] : '';
            $idB = is_string($b['id'] ?? null) ? $b['id'] : '';

            return strcmp($idB, $idA);
        });

        $afterCursor = [];

        foreach ($filtered as $item) {
            if ($params->cursor !== null && !$this->isStrictlyAfterCursor($item, $params->cursor)) {
                continue;
            }

            $afterCursor[] = $item;
        }

        $hasMore = count($afterCursor) > $params->limit;
        $pageItems = array_slice($afterCursor, 0, $params->limit);
        $nextCursor = null;

        if ($hasMore && $pageItems !== []) {
            $last = $pageItems[count($pageItems) - 1];
            $sortKey = is_string($last['created_at'] ?? null) ? $last['created_at'] : '';
            $id = is_string($last['id'] ?? null) ? $last['id'] : '';
            $nextCursor = (new OpaqueCursor($sortKey, $id))->encode();
        }

        return new CursorPage(
            items: $pageItems,
            nextCursor: $nextCursor,
            hasMore: $hasMore,
            limit: $params->limit,
        );
    }

    /**
     * @param array<string, mixed> $item
     */
    private function matchesFilters(array $item, ListQueryParameters $params): bool
    {
        if ($params->locale !== null && ($item['locale'] ?? null) !== $params->locale) {
            return false;
        }

        if ($params->status !== null && ($item['status'] ?? null) !== $params->status) {
            return false;
        }

        if ($params->answered !== null && (bool) ($item['answered'] ?? false) !== $params->answered) {
            return false;
        }

        if ($params->topic !== null) {
            $topics = $item['topics'] ?? [];

            if (!is_array($topics) || !in_array($params->topic, $topics, true)) {
                return false;
            }
        }

        if ($params->since !== null) {
            $createdAt = is_string($item['created_at'] ?? null) ? substr($item['created_at'], 0, 10) : '';

            if ($createdAt === '' || strcmp($createdAt, $params->since) < 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function isStrictlyAfterCursor(array $item, OpaqueCursor $cursor): bool
    {
        $sortKey = is_string($item['created_at'] ?? null) ? $item['created_at'] : '';
        $id = is_string($item['id'] ?? null) ? $item['id'] : '';

        $cmp = strcmp($sortKey, $cursor->sortKey);

        if ($cmp < 0) {
            return true;
        }

        if ($cmp > 0) {
            return false;
        }

        return strcmp($id, $cursor->id) < 0;
    }
}
