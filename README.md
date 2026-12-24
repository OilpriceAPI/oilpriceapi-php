# OilPriceAPI PHP SDK

The official PHP client for source-timestamped oil, gas, refined-product,
futures, and related energy data from [OilPriceAPI](https://www.oilpriceapi.com).

[![Packagist Version](https://img.shields.io/packagist/v/oilpriceapi/oilpriceapi)](https://packagist.org/packages/oilpriceapi/oilpriceapi)
[![PHP Version](https://img.shields.io/packagist/dependency-v/oilpriceapi/oilpriceapi/php)](https://packagist.org/packages/oilpriceapi/oilpriceapi)
[![Tests](https://github.com/OilpriceAPI/oilpriceapi-php/actions/workflows/test.yml/badge.svg)](https://github.com/OilpriceAPI/oilpriceapi-php/actions/workflows/test.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

[Create an API key](https://www.oilpriceapi.com/auth/signup?utm_source=php-sdk) |
[Documentation](https://docs.oilpriceapi.com) |
[API explorer](https://api.oilpriceapi.com/swagger) |
[Pricing](https://www.oilpriceapi.com/pricing?utm_source=php-sdk-limit)

## Install

```bash
composer require oilpriceapi/oilpriceapi
```

## Requirements

- PHP 8.1 or newer
- `ext-curl` and `ext-json` (plus optional core `ext-sodium` for offline Ed25519 response verification)
- API base URL: `https://api.oilpriceapi.com`
- Auth header: `Authorization: Token YOUR_API_KEY`
- Environment variable used by the executable example: `OILPRICEAPI_KEY`

The package has no third-party runtime dependency.

## First Request

The canonical authenticated first request is:

```text
GET /v1/prices/latest?by_code=BRENT_CRUDE_USD
```

Run the packaged, tested example:

```bash
export OILPRICEAPI_KEY="your-api-key"
php vendor/oilpriceapi/oilpriceapi/examples/quickstart.php
```

The same request in application code:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use OilPriceAPI\Client;

$client = new Client(); // reads OILPRICEAPI_KEY
$brent = $client->latest('BRENT_CRUDE_USD');

printf(
    "%s %.2f %s/%s as of %s (source: %s)\n",
    $brent->code,
    $brent->price,
    $brent->currency,
    $brent->unit ?? 'unknown',
    $brent->updatedAt?->format(DATE_ATOM) ?? 'unknown',
    $brent->source ?? 'unknown',
);
```

For missing configuration and actionable 401, 403, and 429 recovery, use the
exact source in [`examples/quickstart.php`](examples/quickstart.php). CI builds
a Composer ZIP, installs it into a clean project, and runs every recovery path
against fixtures.

## Latest Response Compatibility

Production returns a singleton `data` object for the canonical latest-price
request, so `latest('BRENT_CRUDE_USD')` returns one `Price`. The SDK retains
support for a legacy `data.prices[]` envelope, returned as a list, but rejects a
successful response that contains no usable price. Pass a commodity code when
the caller requires a predictable single `Price` result.

`Price` is immutable and exposes `code`, `price`, `currency`, `updatedAt`,
`source`, `change24h`, `name`, `unit`, `type`, and `formatted` when supplied by
the API.

`code`, `price` and `currency` are required; a row missing any of them raises
`ApiException` rather than being defaulted. `currency` in particular is never
assumed to be USD — the catalogue is not USD-only, and a euro-denominated
carbon price labelled in dollars is plausible enough to pass unnoticed. The
descriptive fields are read as strings or refused, never cast, so a payload
that sends `unit` as something other than a string fails loudly instead of
arriving as a mislabelled quantity.

## Several Prices In One Request

`by_code` accepts up to **20 comma-separated commodity codes** on `/v1/prices/latest`,
and `getBatchPrices()` calls `POST /v1/prices/batch` for up to **50 codes** in a
single request:

```php
$prices = $client->getBatchPrices([
    'BRENT_CRUDE_USD',
    'WTI_USD',
    'DIESEL_RETAIL_USD',
    'NATURAL_GAS_USD',
]);

foreach ($prices as $price) {
    printf("%s %.2f %s\n", $price->code, $price->price, $price->currency);
}
```

Comma-separated `latest()` remains supported for backward compatibility (one code
returns a single `Price`; two or more return a `list<Price>`):

```php
$prices = $client->latest('BRENT_CRUDE_USD,WTI_USD,NATURAL_GAS_USD');
```

An unrecognised code returns `400`, with a "did you mean" suggestion — validate
your code list once rather than on every poll.

For current plan allowances and the polling interval that fits them, see
[Rate Limiting](https://docs.oilpriceapi.com/guides/rate-limiting#how-often-to-poll).

## Offline Ed25519 Cryptographic Response Verification

Signed responses from OilPriceAPI include Ed25519 attestation headers
(`X-OilPriceAPI-Key-Id`, `X-OilPriceAPI-Signature-Algorithm`,
`X-OilPriceAPI-Signature-Timestamp`, `X-OilPriceAPI-Content-SHA256`,
`X-OilPriceAPI-Signature`, and `X-OilPriceAPI-Verify-URL`).

The SDK verifies signatures **offline with zero third-party dependencies** using
PHP's core `ext-sodium`, fetching and caching public keys from
`https://api.oilpriceapi.com/.well-known/jwks.json` with automatic refresh on
key rotation (`kid` miss). When a host lacks `ext-sodium`, `verifyReceipt()`
falls back automatically to `POST /v1/verify`.

```php
use OilPriceAPI\Client;

$client = new Client();
$diesel = $client->getUsDieselPrice('PADD3');

$receipt = $client->getLastSignatureReceipt();
if ($receipt !== null) {
    $verified = $client->verifyReceipt($receipt);
    // $verified->verified === true
    // $verified->verificationMethod === 'offline_ed25519' (or 'online_api')
    // Attach $verified->toArray() to invoice/audit records.
}
```

To enforce offline verification automatically on every signed 2xx response, pass
`verifySignatures: true` to the `Client` constructor. See
[`examples/ed25519_and_402_recovery.php`](examples/ed25519_and_402_recovery.php).

## Freight Fuel Surcharge Calculator & US Diesel

Fetch national, PADD district, or state/ZIP DOE/EIA diesel prices and compute
audit-ready Truckload (per-mile MPG) or LTL (step-table / bracket) fuel
surcharges with attached Ed25519 receipts for shipper invoice verification:

```php
// Live DOE/EIA US retail diesel by PADD region (national, PADD1..PADD5, CA)
$gulfDiesel = $client->getUsDieselPrice('PADD3');
$texasDiesel = $client->getDieselPriceByState('TX');
$zipDiesel = $client->getDieselPriceByZip('94102');
$monthlyAvg = $client->getDieselMonthlyAverage('2026-08');

// Truckload per-mile MPG surcharge + audit receipt (with Ed25519 proof attached)
$tlReceipt = $client->calculateFuelSurchargePerMile(
    basePeg: 1.25,
    mpg: 6.0,
    padd: 'national',
    miles: 850.0,
    linehaulAmount: 2400.00,
);
// $tlReceipt->surchargePerMile, $tlReceipt->totalSurcharge, $tlReceipt->toJson()

// LTL step-table surcharge (+0.5% per $0.05 increment above $1.25 base peg)
$ltlReceipt = $client->calculateFuelSurchargeFromStepTable(
    basePeg: 1.25,
    stepIncrement: 0.05,
    percentPerStep: 0.5,
    padd: 'PADD2',
    linehaulAmount: 1200.00,
);
```

You can also call `FuelSurchargeCalculator::perMile()`,
`FuelSurchargeCalculator::fromStepTable()`, and
`FuelSurchargeCalculator::fromBrackets()` directly on any `Price` DTO without
making an HTTP call.

## Marine / Bunker Fuels, Rig Counts, Drilling & Well Production

```php
// Port-specific marine bunker fuels (VLSFO, MGO, IFO380)
$singapore = $client->getBunkerFuelByPort('SGSIN', grade: 'VLSFO');
$ports = $client->getBunkerFuels(ports: ['SGSIN', 'NLRTM', 'USHOU'], grade: 'MGO');
$spread = $client->getBunkerPortSpreads('SGSIN', 'NLRTM', grade: 'VLSFO');

// Rig counts, drilling intelligence & well production
$rigs = $client->getLatestRigCounts();
$fracSpreads = $client->getDrillingIntelligence('frac-spreads');
$txProduction = $client->getWellProductionByState('TX');
$well = $client->getWellProductionByApiNumber('42-123-45678');
```

## Demo Request

The demo endpoint does not require an API key:

```php
$client = new \OilPriceAPI\Client();
foreach ($client->demoPrices() as $price) {
    printf("%s %.2f %s/%s\n",
        $price->code,
        $price->price,
        $price->currency,
        $price->unit ?? 'unknown',
    );
}
```

Demo availability and limits are returned by the endpoint. Authenticated
dataset access and limits vary by plan, source, and account entitlement.

## Historical Prices & Point-in-Time `as_of`

```php
$day = $client->pastDay('BRENT_CRUDE_USD');
$week = $client->pastWeek('BRENT_CRUDE_USD');
$month = $client->pastMonth('BRENT_CRUDE_USD');
$year = $client->pastYear('BRENT_CRUDE_USD');

// Point-in-time query for invoice dispute audits and backtesting
$auditPrices = $client->pastWeek(
    'DIESEL_RETAIL_USD',
    asOf: new DateTimeImmutable('2026-06-15T12:00:00Z'),
);
```

Each method returns a list of immutable `Price` objects.

## Automatic ETag / `304 Not Modified` Conditional Caching

GET requests automatically store server `ETag` validators in a bounded in-memory
LRU cache (`InMemoryEtagCache`, 256 entries by default) and send `If-None-Match`
on subsequent polls. On `304 Not Modified`, the cached JSON payload and its
Ed25519 `SignatureReceipt` are returned transparently and
`$client->wasLastResponseFromCache()` returns `true`.

To share ETag validators across web workers in Laravel (Redis/Memcached),
Symfony, or WordPress (transients), implement `OilPriceAPI\Cache\EtagCacheInterface`
and pass it to `new Client(etagCache: $adapter)`.

- Laravel ServiceProvider, Redis ETag adapter & FSC invoice audit receipt:
  [`examples/laravel_fuel_surcharge_invoice.php`](examples/laravel_fuel_surcharge_invoice.php)
- WordPress / WooCommerce transient ETag adapter & checkout diesel surcharge:
  [`examples/wordpress_woocommerce_diesel_surcharge.php`](examples/wordpress_woocommerce_diesel_surcharge.php)

## Typed Errors, Self-Serve 402 Recovery & Billing Warnings

```php
use OilPriceAPI\BillingWarning;
use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\Exception\AuthenticationException;
use OilPriceAPI\Exception\PaymentRequiredException;
use OilPriceAPI\Exception\RateLimitException;

$client = new Client(
    onBillingWarning: static function (BillingWarning $warning): void {
        // Triggered on 2xx responses carrying X-OilPriceAPI-Billing-Status
        error_log(sprintf('Billing warning (%s): %s', $warning->status, $warning->actionUrl ?? ''));
    },
);

try {
    $brent = $client->latest('BRENT_CRUDE_USD');
} catch (AuthenticationException $error) {
    error_log('Replace OILPRICEAPI_KEY with an active key.');
} catch (PaymentRequiredException $error) {
    // Extends ApiException (statusCode === 402) with self-serve recovery URLs
    error_log(sprintf(
        'Checkout: %s | Credits: %s | Portal: %s',
        $error->getCheckoutUrl() ?? 'n/a',
        $error->getCreditPackCheckoutUrl() ?? 'n/a',
        $error->getPortalUrl() ?? 'n/a',
    ));
} catch (RateLimitException $error) {
    error_log(sprintf('Retry after %d seconds.', $error->retryAfter ?? 0));
} catch (ApiException $error) {
    error_log(sprintf('Request failed with HTTP %d.', $error->statusCode));
}
```

All SDK exceptions extend `ApiException`. `PaymentRequiredException` exposes
`getCheckoutUrl()`, `getCreditPackCheckoutUrl()`, `getUpgradeUrl()`, and
`getPortalUrl()` parsed from 402 responses and includes clickable recovery URLs
in its exception message. `RateLimitException` exposes `retryAfter` and the
server-reported `limit` when present. Proactive `X-OilPriceAPI-Billing-Status`
headers are also inspectable via `$client->getLastBillingWarning()`.

## Retries and Timeouts

The client retries `429` and `5xx` responses with bounded exponential backoff
and honors `Retry-After`.

```php
$client = new \OilPriceAPI\Client(
    apiKey: getenv('OILPRICEAPI_KEY') ?: null,
    timeout: 10.0,
    maxRetries: 2,
);
```

For tests, `baseUrl`, `HttpTransport`, and the retry sleeper are injectable.
The executable example also reads `OILPRICEAPI_BASE_URL` when a fixture or
private compatible endpoint is required.

## Raw GET Escape Hatch

Use `raw()` for a versioned GET route that does not yet have a typed method:

```php
$curve = $client->raw()->get('/v1/futures/brent/curve');
```

Availability varies by dataset, plan, source, and account entitlement. Review
[current access](https://www.oilpriceapi.com/pricing) rather than relying on a
plan claim copied into package metadata.

## Upgrading to 3.0

`Price::fromArray()` is public and documented, and in 3.0 it throws
`ApiException` for payloads 2.x accepted silently: a missing, blank or
non-string `code`, a missing or non-numeric `price`, and an unparseable
timestamp. 2.x manufactured a value in each case — `$0.00`, an empty code, an
invented date — and a manufactured value is indistinguishable from a real
quote once it leaves the SDK.

If you call `Client` methods (`latest()`, the historical period methods,
`demoPrices()`) and already catch `ApiException`, nothing changes: those
methods surfaced malformed data as `ApiException` before. If you call
`Price::fromArray()` on your own payloads, wrap it:

```php
try {
    $price = \OilPriceAPI\Price::fromArray($row);
} catch (\OilPriceAPI\Exception\ApiException $e) {
    // Malformed row. Previously you got a Price carrying manufactured values.
    // Handle or skip it; retrying will not change the payload.
}
```

A legitimate zero or negative price is still preserved, an empty `prices` list
still returns an empty array, and a row with no timestamp is still valid. See
the CHANGELOG for the full table.

## Reviewed Product Facts

The versioned, reviewed contract is
[`product-facts.json`](https://api.oilpriceapi.com/product-facts.json). Mutable
offer, catalog, freshness, entitlement, and data-rights claims should link to
that contract instead of being duplicated in SDK documentation.

Current reviewed catalog wording: a broad catalog spanning crude oil, natural
gas, refined products, futures, marine fuels, carbon markets, metals, forex,
and selected energy-intelligence datasets. See the
[commodity catalog](https://www.oilpriceapi.com/commodities) for current
availability.

Source timestamps describe the values in each response. They do not imply one
sitewide update interval: refresh cadence varies by source, market hours,
dataset, and plan.

Standard plans provide API access, normalization, monitoring, and delivery;
they do not grant ownership of source data or unrestricted raw-data
redistribution rights. See the
[data usage policy](https://www.oilpriceapi.com/legal/data-usage).

## Verify This Repository

```bash
composer validate --strict
composer install
composer test
./scripts/clean-install-smoke.sh
```

The guarded production smoke requires `OILPRICEAPI_TEST_KEY`:

```bash
OILPRICEAPI_KEY="your-test-key" php examples/smoke.php
```

## Support

- [Documentation](https://docs.oilpriceapi.com)
- [API explorer](https://api.oilpriceapi.com/swagger)
- [Status](https://status.oilpriceapi.com)
- [GitHub issues](https://github.com/OilpriceAPI/oilpriceapi-php/issues)
- support@oilpriceapi.com

MIT licensed. See [LICENSE](LICENSE).
