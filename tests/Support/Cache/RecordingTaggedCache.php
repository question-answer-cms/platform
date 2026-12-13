<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Cache;

use QuestionAnswer\Contracts\Cache\TaggedCache;

/**
 * A tag-aware cache in a PHP array, with the invalidation history recorded.
 */
final class RecordingTaggedCache implements TaggedCache
{
    /**
     * @var array<string, mixed>
     */
    private array $values = [];

    /**
     * @var array<string, list<string>>
     */
    private array $tags = [];

    /**
     * @var list<string>
     */
    public array $invalidated = [];

    /**
     * @var list<string>
     */
    public array $written = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value, int $ttlSeconds): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->values[$key]);

        return true;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool
    {
        $this->values[$key] = $value;
        $this->tags[$key] = $tags;
        $this->written[] = $key;

        return true;
    }

    public function invalidateTags(array $tags): void
    {
        foreach ($tags as $tag) {
            $this->invalidated[] = $tag;

            foreach ($this->tags as $key => $entryTags) {
                if (in_array($tag, $entryTags, true)) {
                    unset($this->values[$key], $this->tags[$key]);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->values);
    }
}
