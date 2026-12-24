<?php

declare(strict_types=1);

namespace OilPriceAPI\Tests;

use OilPriceAPI\Cache\CachedResponse;
use OilPriceAPI\Cache\EtagCacheInterface;
use OilPriceAPI\Cache\InMemoryEtagCache;
use OilPriceAPI\Client;
use PHPUnit\Framework\TestCase;

final class EtagCacheTest extends TestCase
{
    public function testAutomaticIfNoneMatchAnd304CacheHitPreservesDataAndSignatureReceipt(): void
    {
        $rawBody = json_encode([
            'status' => 'success',
            'data' => [
                'code' => 'BRENT_CRUDE_USD',
                'price' => 73.45,
                'currency' => 'USD',
                'created_at' => '2026-09-15T12:00:00Z',
            ],
        ], JSON_THROW_ON_ERROR);

        $transport = new MockTransport();
        $transport
            ->queueRaw(200, $rawBody, [
                'ETag' => 'W/"brent-7345"',
                'X-OilPriceAPI-Key-Id' => 'opa-ed25519-2026-v1',
                'X-OilPriceAPI-Signature-Algorithm' => 'Ed25519',
                'X-OilPriceAPI-Signature-Timestamp' => '2026-09-15T12:00:01Z',
                'X-OilPriceAPI-Content-SHA256' => hash('sha256', $rawBody),
                'X-OilPriceAPI-Signature' => 'v1=cached_sig',
            ])
            ->queueRaw(304, '', [
                'ETag' => 'W/"brent-7345"',
                'X-OilPriceAPI-Billing-Status' => 'past_due',
                'X-OilPriceAPI-Billing-Action' => 'https://www.oilpriceapi.com/billing/portal',
            ]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);

        // First call: cache miss (200).
        $first = $client->latest('BRENT_CRUDE_USD');
        $this->assertSame(73.45, $first->price);
        $this->assertFalse($client->wasLastResponseFromCache());
        $this->assertArrayNotHasKey('If-None-Match', $transport->requests[0]['headers']);

        // Second call: sends If-None-Match, receives 304 Not Modified, returns cached Price & receipt.
        $second = $client->latest('BRENT_CRUDE_USD');
        $this->assertSame(73.45, $second->price);
        $this->assertTrue($client->wasLastResponseFromCache());
        $this->assertSame('W/"brent-7345"', $transport->requests[1]['headers']['If-None-Match']);
        $this->assertSame('v1=cached_sig', $client->getLastSignatureReceipt()?->signature);
        $this->assertSame('past_due', $client->getLastBillingWarning()?->status);
    }

    public function testEtagCacheIsIsolatedAcrossApiKeys(): void
    {
        $sharedCache = new InMemoryEtagCache();

        $t1 = new MockTransport();
        $t1->queue(200, ['status' => 'success', 'data' => ['code' => 'WTI_USD', 'price' => 68.00, 'currency' => 'USD']], ['ETag' => '"key1-etag"']);
        $client1 = new Client(apiKey: 'key_one', maxRetries: 0, transport: $t1, etagCache: $sharedCache);
        $client1->latest('WTI_USD');

        $t2 = new MockTransport();
        $t2->queue(200, ['status' => 'success', 'data' => ['code' => 'WTI_USD', 'price' => 68.50, 'currency' => 'USD']], ['ETag' => '"key2-etag"']);
        $client2 = new Client(apiKey: 'key_two', maxRetries: 0, transport: $t2, etagCache: $sharedCache);
        $client2->latest('WTI_USD');

        $this->assertArrayNotHasKey(
            'If-None-Match',
            $t2->requests[0]['headers'],
            'Different API keys sharing a Redis/WordPress ETag store must not share cache entries.',
        );
    }

    public function testInMemoryEtagCacheEnforcesBoundedLruEviction(): void
    {
        $cache = new InMemoryEtagCache(maxEntries: 2);
        $cache->set('a', new CachedResponse('"1"', '{}', []));
        $cache->set('b', new CachedResponse('"2"', '{}', []));

        // Touch 'a' so 'b' becomes least recently used.
        $this->assertSame('"1"', $cache->get('a')?->etag);

        $cache->set('c', new CachedResponse('"3"', '{}', []));

        $this->assertSame(2, $cache->count());
        $this->assertNotNull($cache->get('a'));
        $this->assertNull($cache->get('b'), 'LRU entry must be evicted when capacity is reached');
        $this->assertNotNull($cache->get('c'));
    }

    public function testCachedResponseSerializesAndRestoresForExternalAdapters(): void
    {
        $original = new CachedResponse(
            etag: '"abc"',
            body: '{"status":"success","data":{"code":"WTI_USD","price":70.0,"currency":"USD"}}',
            headers: ['etag' => '"abc"', 'content-type' => 'application/json'],
            statusCode: 200,
            storedAt: 1_700_000_000,
        );

        $restored = CachedResponse::fromArray($original->toArray());
        self::assertInstanceOf(CachedResponse::class, $restored);
        $this->assertSame($original->etag, $restored->etag);
        $this->assertSame($original->body, $restored->body);
        $this->assertSame($original->headers, $restored->headers);
        $this->assertSame($original->storedAt, $restored->storedAt);

        $this->assertNull(CachedResponse::fromArray(['corrupt' => true]));
    }

    public function testDisableEtagCacheOptionSkipsIfNoneMatch(): void
    {
        $transport = new MockTransport();
        $transport
            ->queue(200, ['status' => 'success', 'data' => ['code' => 'WTI_USD', 'price' => 68.00, 'currency' => 'USD']], ['ETag' => '"v1"'])
            ->queue(200, ['status' => 'success', 'data' => ['code' => 'WTI_USD', 'price' => 68.10, 'currency' => 'USD']], ['ETag' => '"v2"']);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport, enableEtagCache: false);
        $client->latest('WTI_USD');
        $client->latest('WTI_USD');

        $this->assertArrayNotHasKey('If-None-Match', $transport->requests[1]['headers']);
    }

    public function testCustomEtagCacheInterfaceImplementationIsUsed(): void
    {
        $store = [];
        $adapter = new class ($store) implements EtagCacheInterface {
            /** @param array<string, array<string, mixed>> $store */
            public function __construct(private array &$store)
            {
            }

            public function get(string $key): ?CachedResponse
            {
                return isset($this->store[$key]) ? CachedResponse::fromArray($this->store[$key]) : null;
            }

            public function set(string $key, CachedResponse $entry): void
            {
                $this->store[$key] = $entry->toArray();
            }

            public function delete(string $key): void
            {
                unset($this->store[$key]);
            }

            public function clear(): void
            {
                $this->store = [];
            }
        };

        $transport = new MockTransport();
        $transport
            ->queue(200, ['status' => 'success', 'data' => ['code' => 'WTI_USD', 'price' => 69.25, 'currency' => 'USD']], ['ETag' => '"ext-1"'])
            ->queueRaw(304, '', ['ETag' => '"ext-1"']);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport, etagCache: $adapter);
        $client->latest('WTI_USD');
        $this->assertCount(1, $store);

        $cachedPrice = $client->latest('WTI_USD');
        $this->assertSame(69.25, $cachedPrice->price);
        $this->assertTrue($client->wasLastResponseFromCache());
    }

    public function testRealCurlTransportHandles304NotModifiedWithoutRedirectError(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'opa-etag-304-');
        self::assertIsString($fixture);
        file_put_contents($fixture, <<<'PHP'
<?php
$etag = '"loopback-brent-v1"';
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    header('ETag: ' . $etag);
    exit;
}
http_response_code(200);
header('Content-Type: application/json');
header('ETag: ' . $etag);
echo json_encode([
    'status' => 'success',
    'data' => [
        'code' => 'BRENT_CRUDE_USD',
        'price' => 74.50,
        'currency' => 'USD',
        'created_at' => '2026-09-15T12:00:00Z',
    ],
]);
PHP);

        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($sock, 'Could not allocate loopback port: ' . $errstr);
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $descriptors = [['pipe', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']];
        $server = proc_open(
            sprintf('exec php -S 127.0.0.1:%d %s', $port, escapeshellarg($fixture)),
            $descriptors,
            $pipes,
            dirname(__DIR__),
            getenv(),
        );
        if (!is_resource($server)) {
            @unlink($fixture);
            $this->markTestSkipped('Could not start loopback server.');
        }

        try {
            $ready = false;
            for ($i = 0; $i < 100; $i++) {
                $conn = @stream_socket_client('tcp://127.0.0.1:' . $port, $e, $es, 0.1);
                if (is_resource($conn)) {
                    fclose($conn);
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            self::assertTrue($ready, 'Loopback server did not start');

            $client = new Client(apiKey: 'loopback_key', baseUrl: 'http://127.0.0.1:' . $port, timeout: 5.0, maxRetries: 0);

            $first = $client->latest('BRENT_CRUDE_USD');
            $this->assertSame(74.50, $first->price);
            $this->assertFalse($client->wasLastResponseFromCache());

            $second = $client->latest('BRENT_CRUDE_USD');
            $this->assertSame(74.50, $second->price);
            $this->assertTrue($client->wasLastResponseFromCache());
        } finally {
            proc_terminate($server);
            proc_close($server);
            @unlink($fixture);
        }
    }
}
