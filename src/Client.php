<?php

declare(strict_types=1);

namespace OilPriceAPI;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use OilPriceAPI\Cache\CachedResponse;
use OilPriceAPI\Cache\EtagCacheInterface;
use OilPriceAPI\Cache\InMemoryEtagCache;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\Exception\AuthenticationException;
use OilPriceAPI\Exception\PaymentRequiredException;
use OilPriceAPI\Exception\RateLimitException;
use OilPriceAPI\Exception\TransportException;
use OilPriceAPI\Http\BodyCapableHttpTransport;
use OilPriceAPI\Http\CurlTransport;
use OilPriceAPI\Http\HttpResponse;
use OilPriceAPI\Http\HttpTransport;

/**
 * OilPriceAPI client.
 *
 * Quick start:
 *
 *     $client = new \OilPriceAPI\Client('your_api_key'); // or set OILPRICEAPI_KEY
 *     $brent  = $client->latest('BRENT_CRUDE_USD');
 *     echo $brent->price; // e.g. XX.XX
 *
 * No API key? Demo mode works out of the box:
 *
 *     $client = new \OilPriceAPI\Client();
 *     $prices = $client->demoPrices();
 */
final class Client
{
    public const VERSION = '3.1.0';
    public const DEFAULT_BASE_URL = 'https://api.oilpriceapi.com';
    public const DEFAULT_TIMEOUT = 10.0;
    public const DEFAULT_MAX_RETRIES = 3;
    public const MAX_BATCH_CODES = 50;

    /** Maximum backoff sleep between retries, in seconds. */
    private const MAX_BACKOFF_SECONDS = 30.0;

    /**
     * Endpoint families that answer without an API key. Matched on a segment
     * boundary - see {@see self::isKeylessPath()} - never as a raw prefix.
     */
    private const DEMO_PATH_ROOT = '/v1/demo';
    private const VERIFY_PATH_ROOT = '/v1/verify';

    /** @var list<string> */
    private const DRILLING_INTELLIGENCE_METRICS = [
        'latest',
        'summary',
        'frac-spreads',
        'well-permits',
        'duc-wells',
        'wells-drilled',
    ];

    /**
     * Error codes for limits that do not refill inside any backoff this client
     * could sleep. Retrying one of these cannot succeed - it only spends more
     * requests against a limit that is already exhausted. Compared
     * case-insensitively against `error_code`, `error.code` and `code`.
     *
     * @var list<string>
     */
    private const DURABLE_QUOTA_CODES = [
        'MONTHLY_QUOTA_EXCEEDED',
        'DAILY_QUOTA_EXCEEDED',
        'QUOTA_EXCEEDED',
        'TRIAL_LIMIT_EXCEEDED',
        'TRIAL_EXPIRED',
        'EMAIL_CONFIRMATION_REQUIRED',
        'DEMO_RATE_LIMIT_EXCEEDED',
    ];

    private readonly ?string $apiKey;
    private readonly string $baseUrl;
    private readonly HttpTransport $transport;
    /** @var Closure(float): void */
    private readonly Closure $sleeper;
    private readonly ?EtagCacheInterface $etagCache;
    /** @var (Closure(BillingWarning): void)|null */
    private readonly ?Closure $onBillingWarning;
    private ?SignatureVerifier $signatureVerifier;

    private ?SignatureReceipt $lastSignatureReceipt = null;
    private ?BillingWarning $lastBillingWarning = null;
    private bool $lastResponseFromCache = false;

    /**
     * @param string|null             $apiKey            API key; falls back to the OILPRICEAPI_KEY
     *                                                   environment variable. May be omitted entirely
     *                                                   for keyless demo mode ({@see demoPrices()}).
     * @param string                  $baseUrl           Override the API base URL (rarely needed)
     * @param float                   $timeout           Per-request timeout in seconds (default 10)
     * @param int                     $maxRetries        Retries on 429/5xx with exponential backoff (default 3)
     * @param HttpTransport|null      $transport         Custom transport (used by tests); defaults to cURL
     * @param callable|null           $sleeper           Injectable sleep function for tests; fn (float $seconds): void
     * @param EtagCacheInterface|null $etagCache         Custom ETag cache (e.g. Redis/WordPress transient adapter)
     * @param bool                    $enableEtagCache   Enable automatic If-None-Match / 304 conditional caching (default true)
     * @param callable|null           $onBillingWarning  Callback invoked when X-OilPriceAPI-Billing-Status is received; fn (BillingWarning $warning): void
     * @param SignatureVerifier|null  $signatureVerifier Custom Ed25519 signature verifier (defaults to JWKS on $baseUrl)
     * @param bool                    $verifySignatures  Automatically verify signed 2xx responses offline (default false)
     */
    public function __construct(
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
        private readonly int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?HttpTransport $transport = null,
        ?callable $sleeper = null,
        ?EtagCacheInterface $etagCache = null,
        bool $enableEtagCache = true,
        ?callable $onBillingWarning = null,
        ?SignatureVerifier $signatureVerifier = null,
        private readonly bool $verifySignatures = false,
    ) {
        $envKey = getenv('OILPRICEAPI_KEY');
        $key = $apiKey ?? ($envKey !== false ? $envKey : null);
        $this->apiKey = ($key !== null && trim($key) !== '') ? trim($key) : null;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport ?? new CurlTransport();
        $this->sleeper = $sleeper !== null
            ? $sleeper(...)
            : static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            };
        $this->etagCache = $enableEtagCache ? ($etagCache ?? new InMemoryEtagCache()) : null;
        $this->onBillingWarning = $onBillingWarning !== null ? $onBillingWarning(...) : null;
        $this->signatureVerifier = $signatureVerifier;
    }

    /**
     * Whether this client was constructed with an API key.
     */
    public function hasApiKey(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * Cryptographic Ed25519 attestation receipt from the most recent response,
     * or null when the response did not include signature headers.
     */
    public function getLastSignatureReceipt(): ?SignatureReceipt
    {
        return $this->lastSignatureReceipt;
    }

    /**
     * Proactive billing warning header captured from the most recent response,
     * or null when the account had no warning header.
     */
    public function getLastBillingWarning(): ?BillingWarning
    {
        return $this->lastBillingWarning;
    }

    /**
     * Whether the most recent GET request was satisfied via an ETag 304 Not Modified cache hit.
     */
    public function wasLastResponseFromCache(): bool
    {
        return $this->lastResponseFromCache;
    }

    /**
     * Clear all entries from the configured ETag conditional cache.
     */
    public function clearEtagCache(): void
    {
        $this->etagCache?->clear();
    }

    /**
     * Return the Ed25519 offline signature verifier bound to this client's base URL.
     */
    public function getSignatureVerifier(): SignatureVerifier
    {
        if ($this->signatureVerifier === null) {
            $this->signatureVerifier = new SignatureVerifier(
                jwksUrl: $this->baseUrl . '/.well-known/jwks.json',
                transport: $this->transport,
                timeout: $this->timeout,
            );
        }

        return $this->signatureVerifier;
    }

    /**
     * Verify a {@see SignatureReceipt}.
     *
     * By default verifies offline via PHP's built-in `ext-sodium` Ed25519
     * against `/.well-known/jwks.json`. When `ext-sodium` is unavailable on the
     * host (or when `$preferOffline` is false), falls back to the stateless
     * public `POST /v1/verify` endpoint.
     */
    public function verifyReceipt(SignatureReceipt $receipt, bool $preferOffline = true): SignatureReceipt
    {
        if ($preferOffline && SignatureVerifier::isSodiumAvailable()) {
            return $this->getSignatureVerifier()->verifyAndMark($receipt);
        }

        $body = $this->postRequest('/v1/verify', $receipt->toVerifyPayload(), [], trackReceipt: false);
        $data = $this->dataOrFail($body, '/v1/verify');

        $valid = ($data['valid'] ?? false) === true;
        $verifiedAt = isset($data['verified_at']) && is_string($data['verified_at'])
            ? $data['verified_at']
            : null;

        return $receipt->withVerification($valid, SignatureReceipt::METHOD_ONLINE_API, $verifiedAt);
    }

    /**
     * Verify the signature receipt captured from the most recent API call.
     *
     * Returns null if the last response was not signed.
     */
    public function verifyLastReceipt(bool $preferOffline = true): ?SignatureReceipt
    {
        if ($this->lastSignatureReceipt === null) {
            return null;
        }

        $verified = $this->verifyReceipt($this->lastSignatureReceipt, $preferOffline);
        $this->lastSignatureReceipt = $verified;

        return $verified;
    }

    /**
     * Get the latest price(s).
     *
     * With a commodity code, returns a single {@see Price}:
     *
     *     $brent = $client->latest('BRENT_CRUDE_USD');
     *
     * Without one, production returns the default latest price. Legacy API
     * responses containing a `prices` array are retained as a list for
     * backward compatibility. Pass a code for a predictable single result.
     *
     * @return Price|list<Price>
     */
    public function latest(?string $byCode = null): Price|array
    {
        $params = $byCode !== null ? ['by_code' => $byCode] : [];
        $body = $this->request('/v1/prices/latest', $params);
        $data = $this->dataOrFail($body, '/v1/prices/latest');

        if (isset($data['prices']) && is_array($data['prices'])) {
            if ($data['prices'] === []) {
                throw new ApiException('Unexpected latest price shape from /v1/prices/latest.', 200, $body);
            }

            return array_map(
                fn (mixed $price): Price => $this->priceOrFail($price, $body, '/v1/prices/latest'),
                array_values($data['prices']),
            );
        }

        return $this->priceOrFail($data, $body, '/v1/prices/latest');
    }

    /**
     * Fetch multiple latest commodity prices in a single request via
     * `POST /v1/prices/batch` (up to 50 codes).
     *
     * Falls back to `GET /v1/prices/multi?codes=...` when a custom v3.0
     * {@see HttpTransport} without {@see BodyCapableHttpTransport} is injected.
     *
     * @param list<string> $codes Commodity codes, e.g. ['BRENT_CRUDE_USD', 'WTI_USD', 'DIESEL_RETAIL_USD']
     *
     * @return list<Price>
     */
    public function getBatchPrices(array $codes): array
    {
        $normalized = [];
        foreach ($codes as $code) {
            $trimmed = trim($code);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        if ($normalized === []) {
            throw new ApiException('getBatchPrices() requires at least one non-empty commodity code.');
        }

        if (count($normalized) > self::MAX_BATCH_CODES) {
            throw new ApiException(sprintf(
                'getBatchPrices() accepts at most %d commodity codes per request (got %d).',
                self::MAX_BATCH_CODES,
                count($normalized),
            ));
        }

        if ($this->transport instanceof BodyCapableHttpTransport) {
            $path = '/v1/prices/batch';
            $body = $this->postRequest($path, ['codes' => $normalized], []);
        } else {
            $path = '/v1/prices/multi';
            $body = $this->request($path, ['codes' => implode(',', $normalized)]);
        }

        $data = $this->dataOrFail($body, $path);

        return $this->priceListOrFail($data, $body, $path);
    }

    /**
     * Prices from the past 24 hours, optionally evaluated as of a point in time.
     *
     * @param string|null                    $byCode Commodity code filter
     * @param DateTimeInterface|string|null  $asOf   Point-in-time ISO-8601 timestamp for audits/backtesting
     *
     * @return list<Price>
     */
    public function pastDay(?string $byCode = null, DateTimeInterface|string|null $asOf = null): array
    {
        return $this->historical('past_day', $byCode, $asOf);
    }

    /**
     * Prices from the past week, optionally evaluated as of a point in time.
     *
     * @param string|null                    $byCode Commodity code filter
     * @param DateTimeInterface|string|null  $asOf   Point-in-time ISO-8601 timestamp for audits/backtesting
     *
     * @return list<Price>
     */
    public function pastWeek(?string $byCode = null, DateTimeInterface|string|null $asOf = null): array
    {
        return $this->historical('past_week', $byCode, $asOf);
    }

    /**
     * Prices from the past month, optionally evaluated as of a point in time.
     *
     * @param string|null                    $byCode Commodity code filter
     * @param DateTimeInterface|string|null  $asOf   Point-in-time ISO-8601 timestamp for audits/backtesting
     *
     * @return list<Price>
     */
    public function pastMonth(?string $byCode = null, DateTimeInterface|string|null $asOf = null): array
    {
        return $this->historical('past_month', $byCode, $asOf);
    }

    /**
     * Prices from the past year, optionally evaluated as of a point in time.
     *
     * @param string|null                    $byCode Commodity code filter
     * @param DateTimeInterface|string|null  $asOf   Point-in-time ISO-8601 timestamp for audits/backtesting
     *
     * @return list<Price>
     */
    public function pastYear(?string $byCode = null, DateTimeInterface|string|null $asOf = null): array
    {
        return $this->historical('past_year', $byCode, $asOf);
    }

    /**
     * Fetch the latest DOE/EIA US retail diesel price nationally or by PADD district.
     *
     * Accepted `$padd` values: `null`/`'national'`/`'US'`, `'PADD1'`..`'PADD5'`
     * (or `'1'`..`'5'`), `'east_coast'`, `'midwest'`, `'gulf_coast'`,
     * `'rocky_mountain'`, `'west_coast'`, `'CA'`/`'california'`.
     */
    public function getUsDieselPrice(?string $padd = null): Price
    {
        try {
            $code = FuelSurchargeCalculator::resolveDieselCode($padd);
        } catch (InvalidArgumentException $e) {
            throw new ApiException($e->getMessage());
        }

        $result = $this->latest($code);
        if (is_array($result)) {
            return $result[0];
        }

        return $result;
    }

    /**
     * Fetch location-based US diesel pricing for a 2-letter US state code via
     * `GET /v1/diesel-prices?state={STATE}`.
     *
     * @return array<string, mixed>
     */
    public function getDieselPriceByState(string $stateCode): array
    {
        $state = strtoupper(trim($stateCode));
        if (preg_match('/^[A-Z]{2}$/', $state) !== 1) {
            throw new ApiException(sprintf(
                'State code must be a two-letter US state abbreviation (e.g. TX, CA); got %s.',
                var_export($stateCode, true),
            ));
        }

        $body = $this->request('/v1/diesel-prices', ['state' => $state]);

        return $this->dataOrFail($body, '/v1/diesel-prices');
    }

    /**
     * Fetch location-based US diesel pricing for a 5-digit US ZIP code via
     * `GET /v1/diesel-prices?zip={ZIP}`.
     *
     * @return array<string, mixed>
     */
    public function getDieselPriceByZip(string $zipCode): array
    {
        $zip = trim($zipCode);
        if (preg_match('/^\d{5}$/', $zip) !== 1) {
            throw new ApiException(sprintf(
                'ZIP code must be a 5-digit US ZIP code (e.g. 94102); got %s.',
                var_export($zipCode, true),
            ));
        }

        $body = $this->request('/v1/diesel-prices', ['zip' => $zip]);

        return $this->dataOrFail($body, '/v1/diesel-prices');
    }

    /**
     * Fetch the calendar-month average of EIA U.S. on-highway retail diesel via
     * `GET /v1/diesel-prices/monthly-average`.
     *
     * @param string|null $month Optional month selector (e.g. '2026-08')
     *
     * @return array<string, mixed>
     */
    public function getDieselMonthlyAverage(?string $month = null): array
    {
        $params = [];
        if ($month !== null && trim($month) !== '') {
            $params['month'] = trim($month);
        }

        $body = $this->request('/v1/diesel-prices/monthly-average', $params);

        return $this->dataOrFail($body, '/v1/diesel-prices/monthly-average');
    }

    /**
     * Fetch live DOE/EIA diesel pricing and produce an audit-ready Truckload
     * per-mile {@see FuelSurchargeReceipt} carrying the response's Ed25519
     * {@see SignatureReceipt} when present.
     */
    public function calculateFuelSurchargePerMile(
        float $basePeg,
        float $mpg,
        ?string $padd = null,
        float $miles = 0.0,
        float $linehaulAmount = 0.0,
    ): FuelSurchargeReceipt {
        $diesel = $this->getUsDieselPrice($padd);

        return FuelSurchargeCalculator::perMile(
            dieselPrice: $diesel,
            basePeg: $basePeg,
            mpg: $mpg,
            miles: $miles,
            linehaulAmount: $linehaulAmount,
            signatureReceipt: $this->getLastSignatureReceipt(),
        );
    }

    /**
     * Fetch live DOE/EIA diesel pricing and produce an audit-ready LTL
     * step-table {@see FuelSurchargeReceipt} carrying the response's Ed25519
     * {@see SignatureReceipt} when present.
     */
    public function calculateFuelSurchargeFromStepTable(
        float $basePeg,
        float $stepIncrement,
        float $percentPerStep,
        ?string $padd = null,
        float $basePercent = 0.0,
        float $linehaulAmount = 0.0,
        float $miles = 0.0,
    ): FuelSurchargeReceipt {
        $diesel = $this->getUsDieselPrice($padd);

        return FuelSurchargeCalculator::fromStepTable(
            dieselPrice: $diesel,
            basePeg: $basePeg,
            stepIncrement: $stepIncrement,
            percentPerStep: $percentPerStep,
            basePercent: $basePercent,
            linehaulAmount: $linehaulAmount,
            miles: $miles,
            signatureReceipt: $this->getLastSignatureReceipt(),
        );
    }

    /**
     * Fetch port-specific marine / bunker fuel prices (`VLSFO`, `MGO`, `IFO380`)
     * via `GET /v1/bunker-fuels/all`.
     *
     * @param list<string>|null $ports Optional UN/LOCODE port filter, e.g. ['SGSIN', 'NLRTM', 'USHOU']
     * @param string|null       $grade Optional marine fuel grade ('VLSFO', 'MGO', 'IFO380')
     *
     * @return array<string, mixed>
     */
    public function getBunkerFuels(?array $ports = null, ?string $grade = null): array
    {
        $params = [];
        if ($ports !== null && $ports !== []) {
            $cleaned = array_values(array_filter(
                array_map(static fn (string $port): string => strtoupper(trim($port)), $ports),
                static fn (string $port): bool => $port !== '',
            ));
            if ($cleaned !== []) {
                $params['ports'] = implode(',', $cleaned);
            }
        }
        if ($grade !== null && trim($grade) !== '') {
            $params['grade'] = strtoupper(trim($grade));
        }

        $body = $this->request('/v1/bunker-fuels/all', $params);

        return $this->dataOrFail($body, '/v1/bunker-fuels/all');
    }

    /**
     * Fetch marine / bunker fuel prices for a specific port via
     * `GET /v1/bunker-fuels/ports/{PORT_CODE}`.
     *
     * @param string      $portCode 3-to-5 character port code (e.g. 'SGSIN', 'NLRTM', 'USHOU')
     * @param string|null $grade    Optional fuel grade ('VLSFO', 'MGO', 'IFO380')
     *
     * @return array<string, mixed>
     */
    public function getBunkerFuelByPort(string $portCode, ?string $grade = null): array
    {
        $port = self::validatePortCode($portCode);
        $params = [];
        if ($grade !== null && trim($grade) !== '') {
            $params['grade'] = strtoupper(trim($grade));
        }

        $path = '/v1/bunker-fuels/ports/' . $port;
        $body = $this->request($path, $params);

        return $this->dataOrFail($body, $path);
    }

    /**
     * Compare marine / bunker fuel prices across ports via
     * `GET /v1/bunker-fuels/compare`.
     *
     * @param list<string> $ports Port codes to compare (at least 2)
     * @param string|null  $grade Optional fuel grade ('VLSFO', 'MGO', 'IFO380')
     *
     * @return array<string, mixed>
     */
    public function compareBunkerPorts(array $ports, ?string $grade = null): array
    {
        $validated = array_map(self::validatePortCode(...), $ports);
        if (count($validated) < 2) {
            throw new ApiException('compareBunkerPorts() requires at least two port codes.');
        }

        $params = ['ports' => implode(',', $validated)];
        if ($grade !== null && trim($grade) !== '') {
            $params['grade'] = strtoupper(trim($grade));
        }

        $body = $this->request('/v1/bunker-fuels/compare', $params);

        return $this->dataOrFail($body, '/v1/bunker-fuels/compare');
    }

    /**
     * Fetch port-to-port marine fuel price spreads via
     * `GET /v1/bunker-fuels/spreads/ports`.
     *
     * @return array<string, mixed>
     */
    public function getBunkerPortSpreads(string $fromPort, string $toPort, ?string $grade = null): array
    {
        $params = [
            'from' => self::validatePortCode($fromPort),
            'to' => self::validatePortCode($toPort),
        ];
        if ($grade !== null && trim($grade) !== '') {
            $params['grade'] = strtoupper(trim($grade));
        }

        $body = $this->request('/v1/bunker-fuels/spreads/ports', $params);

        return $this->dataOrFail($body, '/v1/bunker-fuels/spreads/ports');
    }

    /**
     * Fetch Baker Hughes / EIA rig counts via `GET /v1/rig-counts`.
     *
     * @param string|null           $byCode Optional rig count code (e.g. 'US_RIG_COUNT')
     * @param array<string, scalar> $params Optional query parameters (period, page, per_page)
     *
     * @return array<string, mixed>
     */
    public function getRigCounts(?string $byCode = null, array $params = []): array
    {
        if ($byCode !== null && trim($byCode) !== '') {
            $params['by_code'] = trim($byCode);
        }

        $body = $this->request('/v1/rig-counts', $params);

        return $this->dataOrFail($body, '/v1/rig-counts');
    }

    /**
     * Fetch the latest rig counts via `GET /v1/rig-counts/latest`.
     *
     * @return array<string, mixed>
     */
    public function getLatestRigCounts(?string $period = null): array
    {
        $params = [];
        if ($period !== null && trim($period) !== '') {
            $params['period'] = trim($period);
        }

        $body = $this->request('/v1/rig-counts/latest', $params);

        return $this->dataOrFail($body, '/v1/rig-counts/latest');
    }

    /**
     * Fetch the rig count summary via `GET /v1/rig-counts/summary`.
     *
     * @return array<string, mixed>
     */
    public function getRigCountSummary(): array
    {
        $body = $this->request('/v1/rig-counts/summary', []);

        return $this->dataOrFail($body, '/v1/rig-counts/summary');
    }

    /**
     * Fetch Drilling Intelligence datasets via `GET /v1/drilling-intelligence/{metric}`.
     *
     * Supported metrics: `'latest'` (default), `'summary'`, `'frac-spreads'`,
     * `'well-permits'`, `'duc-wells'`, `'wells-drilled'`.
     *
     * @param string|null           $metric Dataset metric slug (defaults to 'latest')
     * @param array<string, scalar> $params Optional query parameters (state, days, period, page, per_page)
     *
     * @return array<string, mixed>
     */
    public function getDrillingIntelligence(?string $metric = null, array $params = []): array
    {
        $slug = $metric === null || trim($metric) === '' ? 'latest' : strtolower(trim($metric));
        if (!in_array($slug, self::DRILLING_INTELLIGENCE_METRICS, true)) {
            throw new ApiException(sprintf(
                'Unsupported drilling intelligence metric %s. Expected one of: %s.',
                var_export($metric, true),
                implode(', ', self::DRILLING_INTELLIGENCE_METRICS),
            ));
        }

        $path = '/v1/drilling-intelligence/' . $slug;
        $body = $this->request($path, $params);

        return $this->dataOrFail($body, $path);
    }

    /**
     * Fetch Well Production summary via `GET /v1/well-production/summary`.
     *
     * @return array<string, mixed>
     */
    public function getWellProductionSummary(): array
    {
        $body = $this->request('/v1/well-production/summary', []);

        return $this->dataOrFail($body, '/v1/well-production/summary');
    }

    /**
     * Fetch state-level Well Production via `GET /v1/well-production/states/{STATE}`.
     *
     * @return array<string, mixed>
     */
    public function getWellProductionByState(
        string $stateCode,
        ?string $startDate = null,
        ?string $endDate = null,
    ): array {
        $state = strtoupper(trim($stateCode));
        if (preg_match('/^[A-Z]{2}$/', $state) !== 1) {
            throw new ApiException(sprintf(
                'State code must be a two-letter US state abbreviation (e.g. TX, NM); got %s.',
                var_export($stateCode, true),
            ));
        }

        $params = [];
        if ($startDate !== null && trim($startDate) !== '') {
            $params['start_date'] = trim($startDate);
        }
        if ($endDate !== null && trim($endDate) !== '') {
            $params['end_date'] = trim($endDate);
        }

        $path = '/v1/well-production/states/' . $state;
        $body = $this->request($path, $params);

        return $this->dataOrFail($body, $path);
    }

    /**
     * Fetch well-level production by API well number via
     * `GET /v1/well-production/wells/{API_NUMBER}`.
     *
     * @return array<string, mixed>
     */
    public function getWellProductionByApiNumber(string $apiNumber): array
    {
        $digits = preg_replace('/[^0-9]/', '', $apiNumber) ?? '';
        if ($digits === '' || strlen($digits) < 8 || strlen($digits) > 14) {
            throw new ApiException(sprintf(
                'API well number must contain between 8 and 14 digits; got %s.',
                var_export($apiNumber, true),
            ));
        }

        $path = '/v1/well-production/wells/' . $digits;
        $body = $this->request($path, []);

        return $this->dataOrFail($body, $path);
    }

    /**
     * Fetch top producing wells/operators via `GET /v1/well-production/top-producers`.
     *
     * @return array<string, mixed>
     */
    public function getWellProductionTopProducers(?int $limit = null, ?int $months = null): array
    {
        $params = [];
        if ($limit !== null) {
            $params['limit'] = $limit;
        }
        if ($months !== null) {
            $params['months'] = $months;
        }

        $body = $this->request('/v1/well-production/top-producers', $params);

        return $this->dataOrFail($body, '/v1/well-production/top-producers');
    }

    /**
     * Demo prices - works WITHOUT an API key (rate limited per IP).
     *
     * @return list<Price>
     */
    public function demoPrices(): array
    {
        $body = $this->request('/v1/demo/prices', []);
        $data = $this->dataOrFail($body, '/v1/demo/prices');

        return $this->priceListOrFail($data, $body, '/v1/demo/prices');
    }

    /**
     * Escape hatch: call any versioned GET or POST endpoint and get its decoded envelope.
     *
     *     $curve = $client->raw()->get('/v1/futures/brent/curve');
     */
    public function raw(): RawClient
    {
        return new RawClient(
            requester: fn (string $path, array $params): array => $this->request($path, $params),
            postRequester: fn (string $path, array $payload, array $params): array => $this->postRequest($path, $payload, $params),
        );
    }

    /**
     * @return list<Price>
     */
    private function historical(
        string $period,
        ?string $byCode,
        DateTimeInterface|string|null $asOf = null,
    ): array {
        $params = [];
        if ($byCode !== null) {
            $params['by_code'] = $byCode;
        }
        if ($asOf !== null) {
            $params['as_of'] = self::formatAsOf($asOf);
        }

        $path = '/v1/prices/' . $period;
        $body = $this->request($path, $params);
        $data = $this->dataOrFail($body, $path);

        return $this->priceListOrFail($data, $body, $path);
    }

    private static function formatAsOf(DateTimeInterface|string $asOf): string
    {
        if ($asOf instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($asOf)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format(DateTimeInterface::ATOM);
        }

        $trimmed = trim($asOf);
        if ($trimmed === '') {
            throw new ApiException('as_of parameter must not be empty when provided.');
        }

        return $trimmed;
    }

    private static function validatePortCode(string $portCode): string
    {
        $port = strtoupper(trim($portCode));
        if (preg_match('/^[A-Z]{3,5}$/', $port) !== 1) {
            throw new ApiException(sprintf(
                'Port code must be 3 to 5 ASCII letters (e.g. SGSIN, NLRTM, USHOU); got %s.',
                var_export($portCode, true),
            ));
        }

        return $port;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function dataOrFail(array $body, string $path): array
    {
        $data = $body['data'] ?? null;

        if (($body['status'] ?? null) !== 'success' || !is_array($data)) {
            throw new ApiException(
                sprintf('Unexpected response shape from %s.', $path),
                200,
                $body,
            );
        }

        return self::stringKeyed($data);
    }

    /**
     * Decode a list-returning endpoint.
     *
     * A missing or non-array `prices` field is a malformed envelope, not an
     * empty result: returning [] for it reports "no data" for a response the
     * SDK simply failed to understand. An actual empty list stays empty.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $body
     *
     * @return list<Price>
     */
    private function priceListOrFail(array $data, array $body, string $path): array
    {
        if (!array_key_exists('prices', $data) || !is_array($data['prices'])) {
            throw new ApiException(
                sprintf('Unexpected response shape from %s: no price list in the envelope.', $path),
                200,
                $body,
            );
        }

        return array_map(
            fn (mixed $row): Price => $this->priceOrFail($row, $body, $path),
            array_values($data['prices']),
        );
    }

    /**
     * The single validated price-row boundary shared by latest, batch, history and demo.
     *
     * @param array<string, mixed> $body
     */
    private function priceOrFail(mixed $row, array $body, string $path): Price
    {
        if (is_array($row)) {
            try {
                return Price::fromArray(self::stringKeyed($row));
            } catch (ApiException $e) {
                throw new ApiException($this->malformedRowMessage($path, $e->getMessage()), 200, $body);
            }
        }

        throw new ApiException($this->malformedRowMessage($path, 'Price row is not an object.'), 200, $body);
    }

    /**
     * Restore JSON object keys to strings.
     *
     * json_decode(..., true) turns a numeric JSON key such as "2026" into an
     * int array key, so a decoded object is array<array-key, mixed> rather
     * than array<string, mixed>. Casting the keys back is not a cosmetic
     * narrowing: it is the inverse of that decode step, and it makes the
     * array<string, mixed> this SDK declares everywhere actually true.
     *
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $decoded): array
    {
        $keyed = [];
        foreach ($decoded as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }

    private function malformedRowMessage(string $path, string $detail): string
    {
        if ($path === '/v1/prices/latest') {
            return 'Unexpected latest price shape from /v1/prices/latest. ' . $detail;
        }

        return sprintf('Unexpected price row in the response from %s. %s', $path, $detail);
    }

    /**
     * Perform a GET request with conditional ETag caching, retries, and typed error mapping.
     *
     * @param array<string, scalar> $params
     *
     * @return array<string, mixed> Decoded JSON body
     */
    private function request(string $rawPath, array $params): array
    {
        return $this->sendRequest('GET', $rawPath, $params, null, trackReceipt: true);
    }

    /**
     * Perform a JSON POST request with retries and typed error mapping.
     *
     * @param array<string, mixed>  $payload
     * @param array<string, scalar> $params
     *
     * @return array<string, mixed> Decoded JSON body
     */
    private function postRequest(
        string $rawPath,
        array $payload,
        array $params,
        bool $trackReceipt = true,
    ): array {
        if (!$this->transport instanceof BodyCapableHttpTransport) {
            throw new TransportException(sprintf(
                'Configured HttpTransport (%s) does not implement %s, which is required to send '
                . 'JSON POST requests to %s.',
                $this->transport::class,
                BodyCapableHttpTransport::class,
                $rawPath,
            ));
        }

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ApiException(sprintf('Failed to encode JSON request body for %s: %s', $rawPath, $e->getMessage()));
        }

        return $this->sendRequest('POST', $rawPath, $params, $encoded, trackReceipt: $trackReceipt);
    }

    /**
     * @param array<string, scalar> $params
     *
     * @return array<string, mixed> Decoded JSON body
     */
    private function sendRequest(
        string $method,
        string $rawPath,
        array $params,
        ?string $jsonBody,
        bool $trackReceipt,
    ): array {
        $path = $this->normalizeApiPath($rawPath);
        $isKeyless = self::isKeylessPath($path);

        if (!$isKeyless && $this->apiKey === null) {
            throw new AuthenticationException(
                'No API key configured. Pass one to the Client constructor or set the '
                . 'OILPRICEAPI_KEY environment variable. (Keyless demo mode is available '
                . 'via $client->demoPrices().)',
                0,
            );
        }

        $url = $this->baseUrl . $path;
        $this->assertSameOrigin($url, $rawPath);
        if ($params !== []) {
            $url .= (str_contains($path, '?') ? '&' : '?') . http_build_query($params);
        }

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'oilpriceapi-php/' . self::VERSION,
        ];
        if ($jsonBody !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if (!$isKeyless) {
            // Not keyless means the guard above already proved the key is present.
            $headers['Authorization'] = 'Token ' . $this->apiKey;
        }

        $cacheKey = null;
        $cachedEntry = null;
        if ($method === 'GET' && $this->etagCache !== null) {
            $cacheKey = $this->etagCacheKey($url, $isKeyless);
            $cachedEntry = $this->etagCache->get($cacheKey);
            if ($cachedEntry !== null) {
                $headers['If-None-Match'] = $cachedEntry->etag;
            }
        }

        // max() guarantees at least one iteration, so $response is always assigned.
        $attempts = max(1, $this->maxRetries + 1);

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if ($jsonBody !== null && $this->transport instanceof BodyCapableHttpTransport) {
                $response = $this->transport->requestWithBody($method, $url, $headers, $jsonBody, $this->timeout);
            } else {
                $response = $this->transport->request($method, $url, $headers, $this->timeout);
            }

            if (!$this->isRetryable($response) || $attempt === $attempts - 1) {
                break;
            }

            $delay = $this->retryDelay($attempt, $response);
            if ($delay === null) {
                // The server asked us to wait longer than this client's budget.
                // Coming back early would be a second refusal, so stop and let
                // the caller schedule the retry with the guidance on the
                // exception.
                break;
            }

            ($this->sleeper)($delay);
        }

        if ($response->statusCode === 304) {
            return $this->handleNotModified($response, $path, $cacheKey, $cachedEntry, $trackReceipt);
        }

        $this->lastResponseFromCache = false;
        $body = $this->handleResponse($response, $path, $trackReceipt);

        if ($this->etagCache !== null && $cacheKey !== null && $response->statusCode === 200) {
            $etag = $response->header('ETag');
            if ($etag !== null && trim($etag) !== '') {
                $this->etagCache->set(
                    $cacheKey,
                    new CachedResponse(
                        etag: trim($etag),
                        body: $response->body,
                        headers: $response->headers,
                        statusCode: $response->statusCode,
                        storedAt: time(),
                    ),
                );
            }
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function handleNotModified(
        HttpResponse $response,
        string $path,
        ?string $cacheKey,
        ?CachedResponse $cachedEntry,
        bool $trackReceipt,
    ): array {
        $this->recordBillingWarning($response, $path);

        if ($cachedEntry === null) {
            throw new ApiException(
                sprintf('Received HTTP 304 Not Modified from %s without a cached response.', $path),
                304,
            );
        }

        $freshEtag = $response->header('ETag');
        if ($freshEtag !== null && trim($freshEtag) !== '' && $cacheKey !== null && $this->etagCache !== null) {
            $this->etagCache->set(
                $cacheKey,
                new CachedResponse(
                    etag: trim($freshEtag),
                    body: $cachedEntry->body,
                    headers: $cachedEntry->headers,
                    statusCode: $cachedEntry->statusCode,
                    storedAt: time(),
                ),
            );
        }

        $decoded = json_decode($cachedEntry->body, true);
        if (!is_array($decoded)) {
            if ($cacheKey !== null) {
                $this->etagCache?->delete($cacheKey);
            }

            throw new ApiException(
                sprintf('Cached response for %s contained invalid JSON.', $path),
                304,
            );
        }

        $this->lastResponseFromCache = true;
        if ($trackReceipt) {
            $this->lastSignatureReceipt = SignatureReceipt::fromHttpResponse($cachedEntry->toHttpResponse());
        }

        return self::stringKeyed($decoded);
    }

    private function etagCacheKey(string $url, bool $isKeyless): string
    {
        $scope = $isKeyless ? 'public' : hash('sha256', (string) $this->apiKey);

        return $scope . ':' . $url;
    }

    /**
     * Is this path served without an API key?
     *
     * Matched on a segment boundary: exactly `/v1/demo` or `/v1/verify`, or a
     * path below them. A raw prefix match also swallowed paths that merely
     * start with the same characters but are answered by an authenticated
     * endpoint - /v1/demographics, /v1/demo-prices - which then went out with
     * no Authorization header, came back 401, and were reported to the caller
     * as "Invalid API key." about a key that was perfectly valid (#23).
     *
     * Dot segments are never keyless. The server resolves them, so the path we
     * inspect is not the endpoint that answers: /v1/demo/../prices/latest is
     * really /v1/prices/latest and needs the key. Percent-encoded forms count,
     * because some servers decode before resolving. Erring toward "not keyless"
     * is the safe direction - the worst case is sending a valid key to our own
     * origin (already guarded by assertSameOrigin), rather than withholding it.
     */
    private static function isKeylessPath(string $path): bool
    {
        // Only the part before the query/fragment names the endpoint.
        $bare = substr($path, 0, strcspn($path, '?#'));

        foreach (explode('/', $bare) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '.' || $decoded === '..') {
                return false;
            }
        }

        foreach ([self::DEMO_PATH_ROOT, self::VERIFY_PATH_ROOT] as $root) {
            if ($bare === $root || str_starts_with($bare, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a caller-supplied API path to a single leading slash and reject
     * anything that could graft a new authority onto the configured base URL.
     *
     * The base URL and the path are concatenated, so a path that does not start
     * with '/' can turn the base host into URL userinfo
     * ('@evil.tld/v1/prices' resolves to host 'evil.tld' while the SDK still
     * attaches 'Authorization: Token <key>'). Reject those before the
     * credential is ever assembled.
     */
    private function normalizeApiPath(string $path): string
    {
        if ($path === '') {
            throw new ApiException('API path must not be empty; use a path such as /v1/prices/latest.');
        }

        if (preg_match('/[\x00-\x20\x7f]/', $path) === 1) {
            throw $this->offOriginPath($path, 'whitespace and control characters are not allowed');
        }

        if (str_contains($path, '\\')) {
            throw $this->offOriginPath($path, 'backslashes are normalized to slashes by URL parsers');
        }

        // Everything before the query/fragment decides the authority.
        $bare = substr($path, 0, strcspn($path, '?#'));

        if (str_starts_with($bare, '//')) {
            throw $this->offOriginPath($path, 'scheme-relative references change the host');
        }

        if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $bare) === 1) {
            throw $this->offOriginPath($path, 'absolute URLs are not accepted; pass a path such as /v1/prices/latest');
        }

        if (!str_starts_with($path, '/')) {
            $firstSegment = substr($bare, 0, strcspn($bare, '/'));
            if (str_contains($firstSegment, '@')) {
                throw $this->offOriginPath($path, 'userinfo would replace the API host');
            }

            $path = '/' . $path;
        }

        return $path;
    }

    /**
     * Defense in depth: the resolved URL must keep the configured origin.
     */
    private function assertSameOrigin(string $url, string $rawPath): void
    {
        $base = parse_url($this->baseUrl);
        $resolved = parse_url($url);

        if (!is_array($base) || !is_array($resolved)) {
            throw $this->offOriginPath($rawPath, 'the resolved URL could not be parsed');
        }

        if (self::originOf($base) !== self::originOf($resolved)) {
            throw $this->offOriginPath($rawPath, 'the resolved origin differs from the configured base URL');
        }
    }

    /**
     * @param array<string, mixed> $parts
     */
    private static function originOf(array $parts): string
    {
        $scheme = self::lowerPart($parts, 'scheme');
        $host = self::lowerPart($parts, 'host');
        $defaultPorts = ['http' => 80, 'https' => 443];
        $port = $parts['port'] ?? ($defaultPorts[$scheme] ?? null);
        // Any userinfo at all is a mismatch: the configured base URL carries none.
        $userInfo = isset($parts['user']) || isset($parts['pass']) ? 'userinfo@' : '';

        return $scheme . '://' . $userInfo . $host . ':' . (is_int($port) ? (string) $port : '');
    }

    /**
     * A parse_url() part, lowercased. A non-string part is an origin we cannot
     * name, which must not compare equal to one we can - hence '' rather than
     * a cast that would turn null, 0 or false into something plausible.
     *
     * @param array<string, mixed> $parts
     */
    private static function lowerPart(array $parts, string $key): string
    {
        $value = $parts[$key] ?? null;

        return is_string($value) ? strtolower($value) : '';
    }

    private function offOriginPath(string $path, string $reason): ApiException
    {
        return new ApiException(sprintf(
            'Refusing to send the API key to a different origin: path %s is rejected because %s. '
            . 'Pass an API path (for example /v1/prices/latest); use the $baseUrl constructor '
            . 'argument for an intentional proxy or test server.',
            var_export($path, true),
            $reason,
        ));
    }

    private function isRetryable(HttpResponse $response): bool
    {
        if ($response->statusCode >= 500) {
            return true;
        }

        return $response->statusCode === 429 && !$this->isDurableQuotaExhausted($response);
    }

    /**
     * Whether a 429 reports a limit that will not refill inside a retry window.
     */
    private function isDurableQuotaExhausted(HttpResponse $response): bool
    {
        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) {
            return false;
        }

        $candidates = [
            $decoded['error_code'] ?? null,
            $decoded['code'] ?? null,
            is_array($decoded['error'] ?? null) ? ($decoded['error']['code'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array(strtoupper(trim($candidate)), self::DURABLE_QUOTA_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delay before the next attempt, or null when the server's minimum delay
     * exceeds this client's budget and the request must not be retried.
     *
     * Exponential backoff with full jitter when the server gave no usable
     * instruction; the server's own Retry-After wins when it did.
     */
    private function retryDelay(int $attempt, HttpResponse $response): ?float
    {
        $retryAfter = $this->parseRetryAfter($response);
        if ($retryAfter !== null) {
            if ($retryAfter > self::MAX_BACKOFF_SECONDS) {
                return null;
            }

            return (float) $retryAfter;
        }

        $base = min(0.5 * (2 ** $attempt), self::MAX_BACKOFF_SECONDS);
        $jitter = mt_rand(0, 1000) / 1000 * ($base / 2);

        return min($base + $jitter, self::MAX_BACKOFF_SECONDS);
    }

    /**
     * Retry-After in seconds, or null when absent or malformed.
     *
     * A negative delta-seconds value is malformed, not an instruction to retry
     * immediately, so it is discarded in favour of normal backoff. An HTTP-date
     * already in the past does mean "now", and becomes 0.
     */
    private function parseRetryAfter(HttpResponse $response): ?int
    {
        $value = $response->header('Retry-After');
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            $seconds = (int) $value;

            return $seconds < 0 ? null : $seconds;
        }

        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            return max(0, $timestamp - time());
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function handleResponse(HttpResponse $response, string $path, bool $trackReceipt): array
    {
        $decoded = json_decode($response->body, true);
        $body = is_array($decoded) ? self::stringKeyed($decoded) : [];

        if ($response->statusCode === 401) {
            throw new AuthenticationException(
                $this->errorMessage($body, 'Invalid API key'),
                401,
                $body,
            );
        }

        if ($response->statusCode === 402) {
            $this->recordBillingWarning($response, $path);

            throw PaymentRequiredException::fromResponse(
                $body,
                $response,
                $this->errorMessage($body, sprintf('Payment required to access %s', $path)),
            );
        }

        if ($response->statusCode === 429) {
            throw new RateLimitException(
                $this->errorMessage($body, 'Rate limit exceeded'),
                $this->parseRetryAfter($response),
                $response->header('X-RateLimit-Limit'),
                $body,
            );
        }

        if ($response->statusCode === 403) {
            throw new ApiException(
                $this->errorMessage($body, sprintf('Access to %s is not included in your plan', $path))
                . ' Review https://www.oilpriceapi.com/pricing?utm_source=php-sdk-limit for current access options.',
                403,
                $body,
            );
        }

        if ($response->statusCode >= 400) {
            throw new ApiException(
                sprintf('API request to %s failed: %s', $path, $this->errorMessage($body, 'HTTP ' . $response->statusCode)),
                $response->statusCode,
                $body,
            );
        }

        if (!is_array($decoded)) {
            throw new ApiException(
                sprintf('API returned invalid JSON from %s.', $path),
                $response->statusCode,
            );
        }

        $this->recordBillingWarning($response, $path);

        if ($trackReceipt) {
            $receipt = SignatureReceipt::fromHttpResponse($response);
            if ($receipt !== null && $this->verifySignatures) {
                $verified = $this->verifyReceipt($receipt);
                if ($verified->verified !== true) {
                    throw new ApiException(
                        sprintf('Ed25519 signature verification failed for response from %s (kid: %s).', $path, $receipt->keyId),
                        $response->statusCode,
                        $body,
                    );
                }
                $receipt = $verified;
            }
            $this->lastSignatureReceipt = $receipt;
        }

        return $body;
    }

    private function recordBillingWarning(HttpResponse $response, string $path): void
    {
        $warning = BillingWarning::fromHttpResponse($response, $path);
        $this->lastBillingWarning = $warning;

        if ($warning !== null && $this->onBillingWarning !== null) {
            ($this->onBillingWarning)($warning);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function errorMessage(array $body, string $fallback): string
    {
        // Production error envelope: {"error": {"code": ..., "message": ...}}
        $error = $body['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message']) && $error['message'] !== '') {
            return $error['message'];
        }

        foreach (['message', 'error', 'detail'] as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && $body[$key] !== '') {
                return $body[$key];
            }
        }

        $data = $body['data'] ?? null;
        if (is_array($data) && isset($data['message']) && is_string($data['message'])) {
            return $data['message'];
        }

        return $fallback;
    }
}
