<?php

declare(strict_types=1);

/**
 * WordPress / WooCommerce drop-in reference:
 *  1) WordPress transient-backed ETag cache implementing EtagCacheInterface
 *  2) WooCommerce checkout diesel fuel surcharge fee hook using live DOE/EIA
 *     regional PADD diesel pricing + zero-dependency FuelSurchargeCalculator
 *
 * Drop into a WordPress plugin (after loading Composer's vendor/autoload.php)
 * and define `OILPRICEAPI_KEY` in `wp-config.php`.
 */

use OilPriceAPI\Cache\CachedResponse;
use OilPriceAPI\Cache\EtagCacheInterface;
use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;

/**
 * Stores conditional ETag responses in WordPress transients so repeated
 * WooCommerce checkout page loads reuse cached payloads on 304 Not Modified.
 */
final class WordPressTransientEtagCache implements EtagCacheInterface
{
    public function __construct(
        private readonly int $ttlSeconds = 3600,
        private readonly string $prefix = 'opa_etag_',
    ) {
    }

    public function get(string $key): ?CachedResponse
    {
        if (!function_exists('get_transient')) {
            return null;
        }

        $raw = get_transient($this->transientName($key));

        return is_array($raw) ? CachedResponse::fromArray($raw) : null;
    }

    public function set(string $key, CachedResponse $entry): void
    {
        if (!function_exists('set_transient')) {
            return;
        }

        set_transient($this->transientName($key), $entry->toArray(), $this->ttlSeconds);
    }

    public function delete(string $key): void
    {
        if (!function_exists('delete_transient')) {
            return;
        }

        delete_transient($this->transientName($key));
    }

    public function clear(): void
    {
        // WordPress transients expire automatically based on TTL.
    }

    private function transientName(string $key): string
    {
        // WordPress transient names are capped at 172 characters.
        return $this->prefix . substr(hash('sha256', $key), 0, 32);
    }
}

/**
 * Example WooCommerce checkout fee callback:
 *
 *     add_action('woocommerce_cart_calculate_fees', 'opa_add_diesel_fuel_surcharge');
 *
 * @param object $cart WC_Cart instance
 */
function opa_add_diesel_fuel_surcharge(object $cart): void
{
    if (function_exists('is_admin') && is_admin() && (!defined('DOING_AJAX') || !DOING_AJAX)) {
        return;
    }

    $apiKey = defined('OILPRICEAPI_KEY') ? (string) OILPRICEAPI_KEY : (getenv('OILPRICEAPI_KEY') ?: '');
    if ($apiKey === '') {
        return;
    }

    $shippingTotal = method_exists($cart, 'get_shipping_total') ? (float) $cart->get_shipping_total() : 0.0;
    if ($shippingTotal <= 0.0) {
        return;
    }

    $client = new Client(
        apiKey: $apiKey,
        timeout: 5.0,
        maxRetries: 1,
        etagCache: new WordPressTransientEtagCache(ttlSeconds: 3600),
    );

    try {
        // Compute LTL step-table FSC from live US National DOE/EIA retail diesel:
        // Base peg $1.25/gal, +0.5% per $0.05 increment above base peg.
        $receipt = $client->calculateFuelSurchargeFromStepTable(
            basePeg: 1.25,
            stepIncrement: 0.05,
            percentPerStep: 0.5,
            padd: 'national',
            linehaulAmount: $shippingTotal,
        );

        if ($receipt->totalSurcharge !== null && $receipt->totalSurcharge > 0.0 && method_exists($cart, 'add_fee')) {
            $label = sprintf(
                'Fuel Surcharge (%.1f%% @ $%.2f/gal DOE Diesel)',
                $receipt->surchargePercent ?? 0.0,
                $receipt->dieselPrice,
            );
            $cart->add_fee($label, $receipt->totalSurcharge, taxable: false);
        }
    } catch (ApiException $error) {
        // Never break checkout if an upstream request fails; log for ops review.
        error_log('[OilPriceAPI WooCommerce] ' . $error->getMessage());
    }
}
