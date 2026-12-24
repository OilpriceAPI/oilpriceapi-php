<?php

declare(strict_types=1);

/**
 * Laravel integration reference:
 *  1) ETag conditional cache adapter backed by Laravel's cache store (Redis, etc.)
 *  2) ServiceProvider + Facade wiring with proactive billing warning alerts
 *  3) Audit-ready Freight Fuel Surcharge (FSC) invoice receipt with Ed25519 proof
 *
 * Copy the classes below into your Laravel application's `app/Services/` and
 * `app/Providers/` namespaces and register the provider in `bootstrap/providers.php`.
 */

namespace App\Services\OilPriceAPI;

use OilPriceAPI\BillingWarning;
use OilPriceAPI\Cache\CachedResponse;
use OilPriceAPI\Cache\EtagCacheInterface;
use OilPriceAPI\Client;
use OilPriceAPI\FuelSurchargeReceipt;

/**
 * Plug Laravel's Redis / Memcached store into the SDK's automatic ETag cache.
 *
 * Pass `$app->make('cache.store')` (or any PSR-16 / Illuminate Cache repository
 * with `get`, `put`, `forget` methods) into this adapter.
 */
final class LaravelEtagCache implements EtagCacheInterface
{
    /**
     * @param object $store Illuminate\Contracts\Cache\Repository
     */
    public function __construct(
        private readonly object $store,
        private readonly int $ttlSeconds = 3600,
        private readonly string $prefix = 'oilpriceapi:etag:',
    ) {
    }

    public function get(string $key): ?CachedResponse
    {
        /** @var mixed $raw */
        $raw = $this->store->get($this->prefix . hash('sha256', $key));

        return is_array($raw) ? CachedResponse::fromArray($raw) : null;
    }

    public function set(string $key, CachedResponse $entry): void
    {
        $this->store->put($this->prefix . hash('sha256', $key), $entry->toArray(), $this->ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->store->forget($this->prefix . hash('sha256', $key));
    }

    public function clear(): void
    {
        // Scoped keys expire automatically via TTL; avoid flushing unrelated app cache entries.
    }
}

/**
 * Example Freight TMS / ERP invoice service that calculates a DOE/EIA diesel
 * fuel surcharge and attaches a verified Ed25519 attestation receipt.
 */
final class FreightInvoiceSurchargeService
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Generate an audit-ready truckload fuel surcharge receipt for an invoice.
     *
     * @return array<string, mixed> JSON-serializable audit record for invoice storage
     */
    public function buildTruckloadSurchargeReceipt(
        string $invoiceNumber,
        float $miles,
        float $linehaulUsd,
        string $padd = 'national',
        float $basePegUsd = 1.25,
        float $fleetMpg = 6.0,
    ): array {
        $receipt = $this->client->calculateFuelSurchargePerMile(
            basePeg: $basePegUsd,
            mpg: $fleetMpg,
            padd: $padd,
            miles: $miles,
            linehaulAmount: $linehaulUsd,
        );

        // Verify the Ed25519 signature offline before committing the invoice row.
        $verifiedSignature = $receipt->signatureReceipt !== null
            ? $this->client->verifyReceipt($receipt->signatureReceipt)
            : null;

        return [
            'invoice_number' => $invoiceNumber,
            'surcharge' => (new FuelSurchargeReceipt(
                commodityCode: $receipt->commodityCode,
                dieselPrice: $receipt->dieselPrice,
                currency: $receipt->currency,
                basePeg: $receipt->basePeg,
                formula: $receipt->formula,
                surchargePercent: $receipt->surchargePercent,
                surchargePerMile: $receipt->surchargePerMile,
                totalSurcharge: $receipt->totalSurcharge,
                mpg: $receipt->mpg,
                miles: $receipt->miles,
                linehaulAmount: $receipt->linehaulAmount,
                source: $receipt->source,
                priceTimestamp: $receipt->priceTimestamp,
                calculatedAt: $receipt->calculatedAt,
                signatureReceipt: $verifiedSignature,
            ))->toArray(),
        ];
    }

    /**
     * Example factory matching a Laravel AppServiceProvider singleton binding:
     *
     *     $this->app->singleton(Client::class, function ($app): Client {
     *         return FreightInvoiceSurchargeService::makeClient(
     *             apiKey: (string) config('services.oilpriceapi.key'),
     *             cacheStore: $app->make('cache.store'),
     *             logger: static fn (BillingWarning $w) => \Log::warning('OilPriceAPI billing warning', $w->toArray()),
     *         );
     *     });
     *
     * @param callable(BillingWarning): void|null $logger
     */
    public static function makeClient(string $apiKey, object $cacheStore, ?callable $logger = null): Client
    {
        return new Client(
            apiKey: $apiKey,
            etagCache: new LaravelEtagCache($cacheStore),
            onBillingWarning: $logger,
        );
    }
}
