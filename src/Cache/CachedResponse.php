<?php

declare(strict_types=1);

namespace OilPriceAPI\Cache;

use OilPriceAPI\Http\HttpResponse;

/**
 * Immutable cached HTTP response paired with its ETag validator.
 *
 * Stores the exact raw JSON body and headers so conditional 304 Not Modified
 * hits preserve cryptographic Ed25519 signature receipts intact.
 */
final class CachedResponse
{
    /**
     * @param string                $etag       HTTP ETag header value
     * @param string                $body       Raw response body bytes
     * @param array<string, string> $headers    Lowercased response headers
     * @param int                   $statusCode Original HTTP status code (typically 200)
     * @param int                   $storedAt   Unix timestamp when cached
     */
    public function __construct(
        public readonly string $etag,
        public readonly string $body,
        public readonly array $headers,
        public readonly int $statusCode = 200,
        public readonly int $storedAt = 0,
    ) {
    }

    public function toHttpResponse(): HttpResponse
    {
        return new HttpResponse($this->statusCode, $this->headers, $this->body);
    }

    /**
     * Serialize to a plain array for storage in Redis, WordPress transients, or PSR-16 caches.
     *
     * @return array{etag: string, body: string, headers: array<string, string>, status_code: int, stored_at: int}
     */
    public function toArray(): array
    {
        return [
            'etag' => $this->etag,
            'body' => $this->body,
            'headers' => $this->headers,
            'status_code' => $this->statusCode,
            'stored_at' => $this->storedAt,
        ];
    }

    /**
     * Restore a cached response from an array produced by {@see self::toArray()}.
     *
     * Returns null if the stored payload is corrupt or incomplete so callers
     * transparently treat it as a cache miss.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $etag = $data['etag'] ?? null;
        $body = $data['body'] ?? null;
        $headersRaw = $data['headers'] ?? null;

        if (!is_string($etag) || $etag === '' || !is_string($body) || !is_array($headersRaw)) {
            return null;
        }

        $headers = [];
        foreach ($headersRaw as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $headers[strtolower($name)] = $value;
            }
        }

        $statusCode = isset($data['status_code']) && is_int($data['status_code'])
            ? $data['status_code']
            : 200;
        $storedAt = isset($data['stored_at']) && is_int($data['stored_at'])
            ? $data['stored_at']
            : 0;

        return new self($etag, $body, $headers, $statusCode, $storedAt);
    }
}
