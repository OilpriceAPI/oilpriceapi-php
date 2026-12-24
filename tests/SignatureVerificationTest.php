<?php

declare(strict_types=1);

namespace OilPriceAPI\Tests;

use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\SignatureReceipt;
use OilPriceAPI\SignatureVerifier;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end cryptographic Ed25519 verification tests using real
 * sodium_crypto_sign_keypair() vectors, 1-byte tamper rejection,
 * JWKS caching & key rotation, and online POST /v1/verify fallback.
 */
final class SignatureVerificationTest extends TestCase
{
    /**
     * @return array{publicKey: string, secretKey: string, jwk: array<string, string>}
     */
    private static function generateKeypair(string $kid): array
    {
        if (!SignatureVerifier::isSodiumAvailable()) {
            self::markTestSkipped('ext-sodium is required for Ed25519 signing test vectors.');
        }

        $keypair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $secretKey = sodium_crypto_sign_secretkey($keypair);

        return [
            'publicKey' => $publicKey,
            'secretKey' => $secretKey,
            'jwk' => [
                'kty' => 'OKP',
                'crv' => 'Ed25519',
                'alg' => 'EdDSA',
                'use' => 'sig',
                'kid' => $kid,
                'x' => SignatureVerifier::base64UrlEncode($publicKey),
            ],
        ];
    }

    /**
     * Produce exact OilPriceAPI response signature headers for a raw JSON body.
     *
     * @return array<string, string>
     */
    private static function signPayload(
        string $rawBody,
        string $secretKey,
        string $kid,
        string $timestamp = '2026-09-15T14:30:00Z',
    ): array {
        $sha256 = hash('sha256', $rawBody);
        $canonical = $timestamp . '.' . $sha256;
        $rawSig = sodium_crypto_sign_detached($canonical, $secretKey);

        return [
            'X-OilPriceAPI-Key-Id' => $kid,
            'X-OilPriceAPI-Signature-Algorithm' => 'Ed25519',
            'X-OilPriceAPI-Signature-Timestamp' => $timestamp,
            'X-OilPriceAPI-Content-SHA256' => $sha256,
            'X-OilPriceAPI-Signature' => 'v1=' . SignatureVerifier::base64UrlEncode($rawSig),
            'X-OilPriceAPI-Verify-URL' => 'https://www.oilpriceapi.com/verify',
        ];
    }

    public function testOfflineEd25519SignAndVerifySucceedsWithRealKeypair(): void
    {
        $key = self::generateKeypair('opa-ed25519-2026-v1');
        $rawBody = json_encode([
            'status' => 'success',
            'data' => [
                'code' => 'DIESEL_RETAIL_USD',
                'price' => 3.845,
                'currency' => 'USD',
                'created_at' => '2026-09-15T14:00:00Z',
            ],
        ], JSON_THROW_ON_ERROR);
        $headers = self::signPayload($rawBody, $key['secretKey'], 'opa-ed25519-2026-v1');

        $transport = new MockTransport();
        $transport->queue(200, ['keys' => [$key['jwk']]]);

        $verifier = new SignatureVerifier(
            jwksUrl: 'https://api.oilpriceapi.com/.well-known/jwks.json',
            jwksTtl: 3600,
            transport: $transport,
        );

        // Case-insensitive headers verification.
        $mixedCaseHeaders = [
            'x-oilpriceapi-key-id' => $headers['X-OilPriceAPI-Key-Id'],
            'X-OILPRICEAPI-SIGNATURE-ALGORITHM' => $headers['X-OilPriceAPI-Signature-Algorithm'],
            'X-OilPriceAPI-Signature-Timestamp' => $headers['X-OilPriceAPI-Signature-Timestamp'],
            'x-oilpriceapi-content-sha256' => $headers['X-OilPriceAPI-Content-SHA256'],
            'x-oilpriceapi-signature' => $headers['X-OilPriceAPI-Signature'],
            'X-OilPriceAPI-Verify-URL' => $headers['X-OilPriceAPI-Verify-URL'],
        ];

        $this->assertTrue($verifier->verifyHeaders($mixedCaseHeaders, $rawBody));
        $this->assertSame(1, $transport->requestCount(), 'JWKS should be fetched once');

        // Second call within TTL must hit JWKS cache with zero additional HTTP calls.
        $this->assertTrue($verifier->verifyHeaders($mixedCaseHeaders, $rawBody));
        $this->assertSame(1, $transport->requestCount(), 'JWKS must stay cached within TTL');
    }

    public function testOneByteBodyTamperFailsVerification(): void
    {
        $key = self::generateKeypair('opa-ed25519-2026-v1');
        $rawBody = '{"status":"success","data":{"code":"DIESEL_RETAIL_USD","price":3.845,"currency":"USD"}}';
        $headers = self::signPayload($rawBody, $key['secretKey'], 'opa-ed25519-2026-v1');

        $verifier = new SignatureVerifier(staticKeys: ['opa-ed25519-2026-v1' => $key['publicKey']]);
        $this->assertTrue($verifier->verifyHeaders($headers, $rawBody));

        // Flip a single byte in the price (3.845 -> 3.846).
        $tamperedBody = str_replace('3.845', '3.846', $rawBody);
        $this->assertFalse($verifier->verifyHeaders($headers, $tamperedBody));

        // Even if an attacker also rewrites X-OilPriceAPI-Content-SHA256,
        // the Ed25519 signature over timestamp.sha256 still fails.
        $forgedHeaders = $headers;
        $forgedHeaders['X-OilPriceAPI-Content-SHA256'] = hash('sha256', $tamperedBody);
        $this->assertFalse($verifier->verifyHeaders($forgedHeaders, $tamperedBody));
    }

    public function testOneByteSignatureTamperAndWrongTimestampFail(): void
    {
        $key = self::generateKeypair('opa-ed25519-2026-v1');
        $rawBody = '{"status":"success","data":{"code":"WTI_USD","price":71.25,"currency":"USD"}}';
        $headers = self::signPayload($rawBody, $key['secretKey'], 'opa-ed25519-2026-v1');

        $verifier = new SignatureVerifier(staticKeys: ['opa-ed25519-2026-v1' => $key['publicKey']]);

        // Tamper timestamp.
        $wrongTs = $headers;
        $wrongTs['X-OilPriceAPI-Signature-Timestamp'] = '2026-09-15T14:30:01Z';
        $this->assertFalse($verifier->verifyHeaders($wrongTs, $rawBody));

        // Tamper 1 bit of the signature.
        $rawSig = SignatureVerifier::base64UrlDecode(substr($headers['X-OilPriceAPI-Signature'], 3));
        self::assertIsString($rawSig);
        $rawSig[0] = chr(ord($rawSig[0]) ^ 0x01);
        $tamperedSigHeaders = $headers;
        $tamperedSigHeaders['X-OilPriceAPI-Signature'] = 'v1=' . SignatureVerifier::base64UrlEncode($rawSig);
        $this->assertFalse($verifier->verifyHeaders($tamperedSigHeaders, $rawBody));
    }

    public function testJwksAutoRefreshesOnUnknownKeyIdRotation(): void
    {
        $keyV1 = self::generateKeypair('opa-ed25519-2026-v1');
        $keyV2 = self::generateKeypair('opa-ed25519-2026-v2');

        $now = 1_700_000_000;
        $transport = new MockTransport();
        // First JWKS has only v1; after rotation, second JWKS returns v1 + v2.
        $transport
            ->queue(200, ['keys' => [$keyV1['jwk']]])
            ->queue(200, ['keys' => [$keyV1['jwk'], $keyV2['jwk']]]);

        $verifier = new SignatureVerifier(
            jwksUrl: 'https://api.oilpriceapi.com/.well-known/jwks.json',
            jwksTtl: 3600,
            transport: $transport,
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $body1 = '{"status":"success","data":{"code":"BRENT_CRUDE_USD","price":75.00,"currency":"USD"}}';
        $headers1 = self::signPayload($body1, $keyV1['secretKey'], 'opa-ed25519-2026-v1');
        $this->assertTrue($verifier->verifyHeaders($headers1, $body1));
        $this->assertSame(1, $transport->requestCount());

        // 10 seconds later (well inside TTL), server rotates to key v2.
        $now += 10;
        $body2 = '{"status":"success","data":{"code":"BRENT_CRUDE_USD","price":75.50,"currency":"USD"}}';
        $headers2 = self::signPayload($body2, $keyV2['secretKey'], 'opa-ed25519-2026-v2');

        $this->assertTrue($verifier->verifyHeaders($headers2, $body2));
        $this->assertSame(2, $transport->requestCount(), 'Unknown kid must trigger automatic JWKS refresh');
    }

    public function testClientTracksLastSignatureReceiptAndVerifiesOfflineAndOnline(): void
    {
        $key = self::generateKeypair('opa-ed25519-2026-v1');
        $rawBody = json_encode([
            'status' => 'success',
            'data' => ['code' => 'BRENT_CRUDE_USD', 'price' => 74.10, 'currency' => 'USD'],
        ], JSON_THROW_ON_ERROR);
        $sigHeaders = self::signPayload($rawBody, $key['secretKey'], 'opa-ed25519-2026-v1');

        $transport = new MockTransport();
        $transport
            ->queueRaw(200, $rawBody, $sigHeaders)
            ->queue(200, ['keys' => [$key['jwk']]])
            ->queue(200, [
                'status' => 'success',
                'data' => [
                    'valid' => true,
                    'key_id' => 'opa-ed25519-2026-v1',
                    'algorithm' => 'Ed25519',
                    'verified_at' => '2026-09-15T14:35:00Z',
                ],
            ]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);
        $client->latest('BRENT_CRUDE_USD');

        $receipt = $client->getLastSignatureReceipt();
        self::assertInstanceOf(SignatureReceipt::class, $receipt);
        $this->assertSame('opa-ed25519-2026-v1', $receipt->keyId);
        $this->assertSame('Ed25519', $receipt->algorithm);

        // Offline verification via ext-sodium + JWKS.
        $offline = $client->verifyLastReceipt(preferOffline: true);
        self::assertInstanceOf(SignatureReceipt::class, $offline);
        $this->assertTrue($offline->verified);
        $this->assertSame(SignatureReceipt::METHOD_OFFLINE_ED25519, $offline->verificationMethod);

        // Online fallback via POST /v1/verify (keyless).
        $online = $client->verifyReceipt($receipt, preferOffline: false);
        $this->assertTrue($online->verified);
        $this->assertSame(SignatureReceipt::METHOD_ONLINE_API, $online->verificationMethod);
        $this->assertSame('2026-09-15T14:35:00Z', $online->verifiedAt);

        $verifyReq = $transport->requests[2];
        $this->assertSame('POST', $verifyReq['method']);
        $this->assertSame('https://api.oilpriceapi.com/v1/verify', $verifyReq['url']);
        $this->assertArrayNotHasKey('Authorization', $verifyReq['headers'], '/v1/verify is public and keyless');
        $sentPayload = json_decode((string) $verifyReq['body'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($receipt->signature, $sentPayload['signature']);
        $this->assertSame($rawBody, $sentPayload['body']);
    }

    public function testClientAutoVerifyModeRejectsTamperedResponse(): void
    {
        $key = self::generateKeypair('opa-ed25519-2026-v1');
        $rawBody = '{"status":"success","data":{"code":"BRENT_CRUDE_USD","price":74.10,"currency":"USD"}}';
        $sigHeaders = self::signPayload($rawBody, $key['secretKey'], 'opa-ed25519-2026-v1');
        $tamperedBody = str_replace('74.10', '99.99', $rawBody);

        $transport = new MockTransport();
        $transport->queueRaw(200, $tamperedBody, $sigHeaders);

        $verifier = new SignatureVerifier(staticKeys: ['opa-ed25519-2026-v1' => $key['publicKey']]);
        $client = new Client(
            apiKey: 'test_key',
            maxRetries: 0,
            transport: $transport,
            signatureVerifier: $verifier,
            verifySignatures: true,
        );

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Ed25519 signature verification failed');

        $client->latest('BRENT_CRUDE_USD');
    }
}
