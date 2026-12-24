<?php

declare(strict_types=1);

namespace OilPriceAPI;

use Closure;
use OilPriceAPI\Exception\ApiException;

/**
 * Escape hatch for endpoints the SDK does not model explicitly.
 *
 * Returns the full decoded JSON envelope as an associative array, so ANY
 * OilPriceAPI endpoint is reachable without waiting for an SDK release:
 *
 *     $curve = $client->raw()->get('/v1/futures/brent/curve');
 *     foreach ($curve['data']['contracts'] ?? [] as $contract) {
 *         // ...
 *     }
 */
final class RawClient
{
    /**
     * @param Closure(string, array<string, scalar>): array<string, mixed>                             $requester
     * @param (Closure(string, array<string, mixed>, array<string, scalar>): array<string, mixed>)|null $postRequester
     *
     * @internal constructed by {@see Client::raw()}
     */
    public function __construct(
        private readonly Closure $requester,
        private readonly ?Closure $postRequester = null,
    ) {
    }

    /**
     * Perform a GET request against any API path.
     *
     * @param string                $path   API path, e.g. '/v1/futures/brent/curve'
     * @param array<string, scalar> $params Query string parameters
     *
     * @return array<string, mixed> Full decoded JSON response (envelope included)
     */
    public function get(string $path, array $params = []): array
    {
        return ($this->requester)($path, $params);
    }

    /**
     * Perform a JSON POST request against any API path.
     *
     * @param string                $path    API path, e.g. '/v1/prices/batch'
     * @param array<string, mixed>  $payload JSON request payload
     * @param array<string, scalar> $params  Optional query string parameters
     *
     * @return array<string, mixed> Full decoded JSON response (envelope included)
     */
    public function post(string $path, array $payload = [], array $params = []): array
    {
        if ($this->postRequester === null) {
            throw new ApiException('POST requests are not configured on this RawClient instance.');
        }

        return ($this->postRequester)($path, $payload, $params);
    }
}
