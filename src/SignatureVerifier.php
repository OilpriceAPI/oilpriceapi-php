<?php

declare(strict_types=1);

namespace OilPriceAPI;

use Closure;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\Http\CurlTransport;
use OilPriceAPI\Http\HttpTransport;

/**
 * Zero-dependency offline Ed25519 cryptographic response verifier.
 *
 * Uses PHP's built-in core `ext-sodium` (`sodium_crypto_sign_verify_detached`),
 * `hash('sha256', ...)`, and constant-time `hash_equals()` to verify signed
 * OilPriceAPI responses without any third-party Composer dependency.
 *
 * Public keys are fetched from `/.well-known/jwks.json` (RFC 8037 OKP Ed25519
 * JWKs), cached for `$jwksTtl` seconds, and automatically refreshed once when
 * an unknown `kid` is encountered during key rotation.
 */
final class SignatureVerifier
{
    public const DEFAULT_JWKS_URL = 'https://api.oilpriceapi.com/.well-known/jwks.json';
    public const DEFAULT_JWKS_TTL = 3600;
    public const EXPECTED_ALGORITHM = 'Ed25519';
    public const SIGNATURE_PREFIX = 'v1=';

    private const PUBLIC_KEY_BYTES = 32;
    private const SIGNATURE_BYTES = 64;

    private readonly HttpTransport $transport;
    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @var array<string, non-empty-string> Map of kid => raw 32-byte Ed25519 public key */
    private array $keys = [];
    private ?int $fetchedAt = null;
    private readonly bool $hasStaticKeysOnly;

    /**
     * @param string                      $jwksUrl   JWKS endpoint URL
     * @param int                         $jwksTtl   JWKS cache TTL in seconds (default 3600)
     * @param HttpTransport|null          $transport HTTP transport used to fetch JWKS
     * @param float                       $timeout   JWKS request timeout in seconds
     * @param callable|null               $clock     Injectable clock fn (): int for tests
     * @param array<string, string>|null  $staticKeys Optional preloaded map of kid => raw 32-byte key or base64url x
     */
    public function __construct(
        private readonly string $jwksUrl = self::DEFAULT_JWKS_URL,
        private readonly int $jwksTtl = self::DEFAULT_JWKS_TTL,
        ?HttpTransport $transport = null,
        private readonly float $timeout = 10.0,
        ?callable $clock = null,
        ?array $staticKeys = null,
    ) {
        $this->transport = $transport ?? new CurlTransport();
        $this->clock = $clock !== null
            ? $clock(...)
            : static fn (): int => time();

        if ($staticKeys !== null) {
            foreach ($staticKeys as $kid => $keyMaterial) {
                $rawKey = self::normalizePublicKey($keyMaterial);
                if ($rawKey !== null) {
                    $this->keys[$kid] = $rawKey;
                }
            }
            $this->fetchedAt = ($this->clock)();
            $this->hasStaticKeysOnly = true;
        } else {
            $this->hasStaticKeysOnly = false;
        }
    }

    /**
     * Whether core ext-sodium Ed25519 verification is available in this PHP runtime.
     */
    public static function isSodiumAvailable(): bool
    {
        return extension_loaded('sodium') && function_exists('sodium_crypto_sign_verify_detached');
    }

    /**
     * Verify a {@see SignatureReceipt} offline using Ed25519.
     *
     * @throws ApiException when `ext-sodium` is unavailable in this PHP runtime
     */
    public function verifyReceipt(SignatureReceipt $receipt): bool
    {
        if (!self::isSodiumAvailable()) {
            throw new ApiException(
                'Offline Ed25519 verification requires PHP ext-sodium. '
                . 'Enable ext-sodium or use $client->verifyReceipt($receipt, preferOffline: false) '
                . 'to verify via POST /v1/verify.',
            );
        }

        if ($receipt->algorithm !== self::EXPECTED_ALGORITHM) {
            return false;
        }

        if ($receipt->timestamp === '') {
            return false;
        }

        if (preg_match('/^[0-9a-f]{64}$/i', $receipt->contentSha256) !== 1) {
            return false;
        }

        $computedSha256 = hash('sha256', $receipt->rawBody);
        if (!hash_equals(strtolower($receipt->contentSha256), $computedSha256)) {
            return false;
        }

        $rawSignature = self::decodeSignature($receipt->signature);
        if ($rawSignature === null) {
            return false;
        }

        $publicKey = $this->resolvePublicKey($receipt->keyId);
        if ($publicKey === null) {
            return false;
        }

        $canonicalMessage = $receipt->timestamp . '.' . $computedSha256;

        return sodium_crypto_sign_verify_detached($rawSignature, $canonicalMessage, $publicKey);
    }

    /**
     * Verify raw response headers and body offline using Ed25519.
     *
     * @param array<string, string> $headers Response headers (any casing)
     *
     * @throws ApiException when `ext-sodium` is unavailable
     */
    public function verifyHeaders(array $headers, string $rawBody): bool
    {
        $receipt = SignatureReceipt::fromHeaders($headers, $rawBody);
        if ($receipt === null) {
            return false;
        }

        return $this->verifyReceipt($receipt);
    }

    /**
     * Verify a receipt offline and return a new {@see SignatureReceipt} with
     * `verified`, `verificationMethod`, and `verifiedAt` populated.
     *
     * @throws ApiException when `ext-sodium` is unavailable
     */
    public function verifyAndMark(SignatureReceipt $receipt): SignatureReceipt
    {
        $valid = $this->verifyReceipt($receipt);

        return $receipt->withVerification($valid, SignatureReceipt::METHOD_OFFLINE_ED25519);
    }

    /**
     * Force a fresh JWKS fetch and replace the cached key set.
     *
     * @return array<string, non-empty-string>
     */
    public function refreshJwks(): array
    {
        $response = $this->transport->request(
            'GET',
            $this->jwksUrl,
            [
                'Accept' => 'application/json',
                'User-Agent' => 'oilpriceapi-php/' . Client::VERSION,
            ],
            $this->timeout,
        );

        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new ApiException(
                sprintf('Failed to fetch JWKS from %s (HTTP %d).', $this->jwksUrl, $response->statusCode),
                $response->statusCode,
            );
        }

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || !isset($decoded['keys']) || !is_array($decoded['keys'])) {
            throw new ApiException(sprintf('Invalid JWKS payload returned from %s.', $this->jwksUrl), $response->statusCode);
        }

        $parsed = [];
        foreach ($decoded['keys'] as $jwk) {
            if (!is_array($jwk)) {
                continue;
            }
            if (($jwk['kty'] ?? null) !== 'OKP' || ($jwk['crv'] ?? null) !== 'Ed25519') {
                continue;
            }
            $kid = $jwk['kid'] ?? null;
            $x = $jwk['x'] ?? null;
            if (!is_string($kid) || trim($kid) === '' || !is_string($x) || $x === '') {
                continue;
            }
            $rawKey = self::base64UrlDecode($x);
            if ($rawKey !== null && strlen($rawKey) === self::PUBLIC_KEY_BYTES) {
                $parsed[trim($kid)] = $rawKey;
            }
        }

        $this->keys = $parsed;
        $this->fetchedAt = ($this->clock)();

        return $this->keys;
    }

    /**
     * Clear cached JWKS keys so the next verification fetches fresh keys.
     */
    public function clearCache(): void
    {
        if (!$this->hasStaticKeysOnly) {
            $this->keys = [];
            $this->fetchedAt = null;
        }
    }

    /**
     * Strict RFC 4648 base64url decoder.
     */
    public static function base64UrlDecode(string $input): ?string
    {
        if ($input === '' || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $input) !== 1) {
            return null;
        }

        $remainder = strlen($input) % 4;
        if ($remainder === 1) {
            return null;
        }

        $padded = $remainder === 0 ? $input : $input . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * RFC 4648 base64url encoder without padding.
     */
    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Resolve a raw 32-byte public key for `$kid`, refreshing JWKS when the
     * cache is expired or when an unknown `kid` is encountered (key rotation).
     *
     * @return non-empty-string|null
     */
    private function resolvePublicKey(string $kid): ?string
    {
        if ($this->hasStaticKeysOnly) {
            return $this->keys[$kid] ?? null;
        }

        $now = ($this->clock)();
        $expired = $this->fetchedAt === null || ($now - $this->fetchedAt) >= $this->jwksTtl;

        if ($expired) {
            $this->refreshJwks();

            return $this->keys[$kid] ?? null;
        }

        if (isset($this->keys[$kid])) {
            return $this->keys[$kid];
        }

        // Unknown kid while cache is still warm -> key rotation auto-refresh.
        $this->refreshJwks();

        return $this->keys[$kid] ?? null;
    }

    /**
     * @return non-empty-string|null
     */
    private static function decodeSignature(string $signatureHeader): ?string
    {
        if (!str_starts_with($signatureHeader, self::SIGNATURE_PREFIX)) {
            return null;
        }

        $encoded = substr($signatureHeader, strlen(self::SIGNATURE_PREFIX));
        $raw = self::base64UrlDecode($encoded);
        if ($raw === null || strlen($raw) !== self::SIGNATURE_BYTES) {
            return null;
        }

        return $raw;
    }

    /**
     * @return non-empty-string|null
     */
    private static function normalizePublicKey(string $keyMaterial): ?string
    {
        if (strlen($keyMaterial) === self::PUBLIC_KEY_BYTES) {
            return $keyMaterial;
        }

        $decoded = self::base64UrlDecode($keyMaterial);
        if ($decoded !== null && strlen($decoded) === self::PUBLIC_KEY_BYTES) {
            return $decoded;
        }

        return null;
    }
}
