<?php

declare(strict_types=1);

namespace OilPriceAPI\Tests;

use OilPriceAPI\Http\BodyCapableHttpTransport;
use OilPriceAPI\Http\HttpResponse;
use RuntimeException;

/**
 * Queue-based fake transport. No network access in tests.
 */
final class MockTransport implements BodyCapableHttpTransport
{
    /** @var list<HttpResponse> */
    private array $queue = [];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string, timeout: float}> */
    public array $requests = [];

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    public function queue(int $statusCode, array $body = [], array $headers = []): self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }

        $this->queue[] = new HttpResponse($statusCode, $normalized, json_encode($body, JSON_THROW_ON_ERROR));

        return $this;
    }

    /**
     * @param array<string, string> $headers
     */
    public function queueRaw(int $statusCode, string $body, array $headers = []): self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }

        $this->queue[] = new HttpResponse($statusCode, $normalized, $body);

        return $this;
    }

    public function request(string $method, string $url, array $headers, float $timeout): HttpResponse
    {
        return $this->requestWithBody($method, $url, $headers, null, $timeout);
    }

    public function requestWithBody(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
    ): HttpResponse {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
        ];

        $response = array_shift($this->queue);
        if ($response === null) {
            throw new RuntimeException('MockTransport queue exhausted for ' . $url);
        }

        return $response;
    }

    public function requestCount(): int
    {
        return count($this->requests);
    }
}
