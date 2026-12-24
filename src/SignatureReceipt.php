<?php

declare(strict_types=1);

namespace OilPriceAPI;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OilPriceAPI\Http\HttpResponse;

/**
 * Immutable Ed25519 cryptographic attestation receipt captured from an
 * OilPriceAPI response.
 *
 * Attach `$receipt->toArray()` to freight invoices, ERP audit logs, or
 * counterparty dispute packets so any third party can independently verify
 * that OilPriceAPI signed the exact response payload at the recorded time.
 */
final class SignatureReceipt
{
    public const HEADER_KEY_ID = 'X-OilPriceAPI-Key-Id';
    public const HEADER_ALGORITHM = 'X-OilPriceAPI-Signature-Algorithm';
    public const HEADER_TIMESTAMP = 'X-OilPriceAPI-Signature-Timestamp';
    public const HEADER_CONTENT_SHA256 = 'X-OilPriceAPI-Content-SHA256';
    public const HEADER_SIGNATURE = 'X-OilPriceAPI-Signature';
    public const HEADER_VERIFY_URL = 'X-OilPriceAPI-Verify-URL';

    public const DEFAULT_VERIFY_URL = 'https://www.oilpriceapi.com/verify';
    public const METHOD_OFFLINE_ED25519 = 'offline_ed25519';
    public const METHOD_ONLINE_API = 'online_api';

    public function __construct(
        public readonly string $keyId,
        public readonly string $algorithm,
        public readonly string $timestamp,
        public readonly string $contentSha256,
        public readonly string $signature,
        public readonly string $rawBody,
        public readonly ?string $verifyUrl = self::DEFAULT_VERIFY_URL,
        public readonly ?bool $verified = null,
        public readonly ?string $verificationMethod = null,
        public readonly ?string $verifiedAt = null,
    ) {
    }

    /**
     * Extract a signature receipt from an {@see HttpResponse}, or return null
     * when the response does not carry cryptographic attestation headers.
     */
    public static function fromHttpResponse(HttpResponse $response): ?self
    {
        return self::fromHeaders($response->headers, $response->body);
    }

    /**
     * Extract a signature receipt from an arbitrary header map (any casing) and
     * raw response body. Returns null if any required header is absent.
     *
     * @param array<string, string> $headers
     */
    public static function fromHeaders(array $headers, string $rawBody): ?self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = trim($value);
        }

        $keyId = $normalized[strtolower(self::HEADER_KEY_ID)] ?? '';
        $algorithm = $normalized[strtolower(self::HEADER_ALGORITHM)] ?? '';
        $timestamp = $normalized[strtolower(self::HEADER_TIMESTAMP)] ?? '';
        $contentSha256 = $normalized[strtolower(self::HEADER_CONTENT_SHA256)] ?? '';
        $signature = $normalized[strtolower(self::HEADER_SIGNATURE)] ?? '';

        if (
            $keyId === ''
            || $algorithm === ''
            || $timestamp === ''
            || $contentSha256 === ''
            || $signature === ''
        ) {
            return null;
        }

        $verifyUrl = $normalized[strtolower(self::HEADER_VERIFY_URL)] ?? self::DEFAULT_VERIFY_URL;
        if ($verifyUrl === '') {
            $verifyUrl = self::DEFAULT_VERIFY_URL;
        }

        return new self(
            keyId: $keyId,
            algorithm: $algorithm,
            timestamp: $timestamp,
            contentSha256: $contentSha256,
            signature: $signature,
            rawBody: $rawBody,
            verifyUrl: $verifyUrl,
        );
    }

    /**
     * Return a copy carrying the recorded verification result.
     */
    public function withVerification(bool $valid, string $method, ?string $verifiedAt = null): self
    {
        return new self(
            keyId: $this->keyId,
            algorithm: $this->algorithm,
            timestamp: $this->timestamp,
            contentSha256: $this->contentSha256,
            signature: $this->signature,
            rawBody: $this->rawBody,
            verifyUrl: $this->verifyUrl,
            verified: $valid,
            verificationMethod: $method,
            verifiedAt: $verifiedAt ?? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
        );
    }

    /**
     * Canonical payload expected by `POST /v1/verify`.
     *
     * @return array{timestamp: string, signature: string, content_sha256: string, body: string}
     */
    public function toVerifyPayload(): array
    {
        return [
            'timestamp' => $this->timestamp,
            'signature' => $this->signature,
            'content_sha256' => $this->contentSha256,
            'body' => $this->rawBody,
        ];
    }

    /**
     * Audit-ready associative array representation suitable for ERP/TMS invoice storage.
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $includeRawBody = false): array
    {
        $result = [
            'key_id' => $this->keyId,
            'algorithm' => $this->algorithm,
            'timestamp' => $this->timestamp,
            'content_sha256' => $this->contentSha256,
            'signature' => $this->signature,
            'verify_url' => $this->verifyUrl,
            'verified' => $this->verified,
            'verification_method' => $this->verificationMethod,
            'verified_at' => $this->verifiedAt,
        ];

        if ($includeRawBody) {
            $result['raw_body'] = $this->rawBody;
        }

        return $result;
    }
}
