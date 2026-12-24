<?php

declare(strict_types=1);

namespace OilPriceAPI\Http;

use OilPriceAPI\Exception\TransportException;

/**
 * Extension of {@see HttpTransport} for transports that can send request bodies
 * (such as JSON POST payloads to /v1/prices/batch or /v1/verify).
 *
 * Kept as a sub-interface rather than adding a parameter to
 * {@see HttpTransport::request()} so existing custom transports written against
 * 3.0.x remain 100% interface-compatible.
 */
interface BodyCapableHttpTransport extends HttpTransport
{
    /**
     * Execute an HTTP request with an optional raw request body.
     *
     * @param string                $method  HTTP method (GET, POST, ...)
     * @param string                $url     Absolute URL including query string
     * @param array<string, string> $headers Request headers
     * @param string|null           $body    Raw request body, or null for bodyless requests
     * @param float                 $timeout Total request timeout in seconds
     *
     * @throws TransportException on network-level failure
     */
    public function requestWithBody(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
    ): HttpResponse;
}
