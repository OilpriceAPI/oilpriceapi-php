<?php

declare(strict_types=1);

namespace OilPriceAPI\Cache;

/**
 * Minimal ETag conditional-caching store.
 *
 * The SDK ships with a bounded in-memory implementation
 * ({@see InMemoryEtagCache}) with zero third-party dependencies. Applications
 * running Laravel, Symfony, WordPress, or any PSR-16 cache can implement this
 * interface to share conditional ETag validators across requests via Redis,
 * Memcached, or WordPress transients.
 */
interface EtagCacheInterface
{
    public function get(string $key): ?CachedResponse;

    public function set(string $key, CachedResponse $entry): void;

    public function delete(string $key): void;

    public function clear(): void;
}
