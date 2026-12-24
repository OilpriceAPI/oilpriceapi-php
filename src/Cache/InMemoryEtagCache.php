<?php

declare(strict_types=1);

namespace OilPriceAPI\Cache;

use InvalidArgumentException;

/**
 * Lightweight bounded LRU in-memory ETag cache.
 *
 * Safe for long-running PHP processes (Laravel Octane, RoadRunner, queue
 * workers) because the entry count is strictly bounded.
 */
final class InMemoryEtagCache implements EtagCacheInterface
{
    public const DEFAULT_MAX_ENTRIES = 256;

    private readonly int $maxEntries;

    /** @var array<string, CachedResponse> */
    private array $entries = [];

    public function __construct(int $maxEntries = self::DEFAULT_MAX_ENTRIES)
    {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('maxEntries must be at least 1.');
        }

        $this->maxEntries = $maxEntries;
    }

    public function get(string $key): ?CachedResponse
    {
        if (!array_key_exists($key, $this->entries)) {
            return null;
        }

        // Refresh recency for LRU eviction.
        $entry = $this->entries[$key];
        unset($this->entries[$key]);
        $this->entries[$key] = $entry;

        return $entry;
    }

    public function set(string $key, CachedResponse $entry): void
    {
        if (array_key_exists($key, $this->entries)) {
            unset($this->entries[$key]);
        } elseif (count($this->entries) >= $this->maxEntries) {
            $oldestKey = array_key_first($this->entries);
            unset($this->entries[$oldestKey]);
        }

        $this->entries[$key] = $entry;
    }

    public function delete(string $key): void
    {
        unset($this->entries[$key]);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function count(): int
    {
        return count($this->entries);
    }
}
