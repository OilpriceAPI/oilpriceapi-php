<?php

declare(strict_types=1);

namespace OilPriceAPI\Exception;

use OilPriceAPI\BillingWarning;
use OilPriceAPI\Http\HttpResponse;

/**
 * Thrown when the API responds with HTTP 402 Payment Required.
 *
 * Extends {@see ApiException} so existing callers catching `ApiException` and
 * inspecting `$e->statusCode === 402` continue to work without changes, while
 * giving integrations typed access to self-serve checkout, credit-pack,
 * upgrade, and billing portal recovery URLs.
 */
final class PaymentRequiredException extends ApiException
{
    public const DEFAULT_UPGRADE_URL = 'https://www.oilpriceapi.com/pricing?utm_source=php-sdk-limit';

    /**
     * @param string               $message                Human-readable error message
     * @param array<string, mixed> $responseBody           Decoded 402 response body
     * @param string|null          $checkoutUrl            Account-bound direct Stripe Checkout URL
     * @param string|null          $creditPackCheckoutUrl  One-time credit pack checkout URL
     * @param string|null          $upgradeUrl             Plan upgrade URL
     * @param string|null          $portalUrl              Billing portal URL (for past_due / payment_failed)
     * @param string|null          $billingWarningStatus   Billing status (e.g. 'past_due', 'payment_failed')
     */
    public function __construct(
        string $message = 'Payment required.',
        array $responseBody = [],
        public readonly ?string $checkoutUrl = null,
        public readonly ?string $creditPackCheckoutUrl = null,
        public readonly ?string $upgradeUrl = null,
        public readonly ?string $portalUrl = null,
        public readonly ?string $billingWarningStatus = null,
    ) {
        parent::__construct(
            self::formatMessage(
                $message,
                $checkoutUrl,
                $creditPackCheckoutUrl,
                $upgradeUrl,
                $portalUrl,
            ),
            402,
            $responseBody,
        );
    }

    /**
     * Build a PaymentRequiredException from a 402 HTTP response and decoded body.
     *
     * @param array<string, mixed> $body
     */
    public static function fromResponse(
        array $body,
        HttpResponse $response,
        string $message,
    ): self {
        $checkoutUrl = self::firstUrl([
            self::nestedString($body, ['checkout_url']),
            self::nestedString($body, ['recommended_plan', 'checkout_url']),
            self::nestedString($body, ['error', 'checkout_url']),
            self::nestedString($body, ['options', 'upgrade', 'checkout_url']),
            self::nestedString($body, ['options', 'upgrade', 'url']),
            self::nestedString($body, ['cta', 'url']),
        ]);

        $creditPackCheckoutUrl = self::firstUrl([
            self::nestedString($body, ['credit_pack_checkout_url']),
            self::nestedString($body, ['error', 'credit_pack_checkout_url']),
            self::nestedString($body, ['credit_pack', 'checkout_url']),
            self::nestedString($body, ['credit_pack', 'url']),
            self::nestedString($body, ['options', 'credits', 'checkout_url']),
            self::nestedString($body, ['options', 'credits', 'url']),
            self::nestedString($body, ['options', 'credit_pack', 'checkout_url']),
            self::nestedString($body, ['options', 'credit_pack', 'url']),
        ]);

        $upgradeUrl = self::firstUrl([
            self::nestedString($body, ['upgrade_url']),
            self::nestedString($body, ['error', 'upgrade_url']),
            self::nestedString($body, ['options', 'upgrade', 'url']),
            self::nestedString($body, ['cta', 'url']),
            $checkoutUrl,
        ]);

        $portalUrl = self::firstUrl([
            self::nestedString($body, ['portal_url']),
            self::nestedString($body, ['billing_portal_url']),
            self::nestedString($body, ['billing_warning', 'action_url']),
            self::nestedString($body, ['options', 'portal', 'url']),
            self::nestedString($body, ['error', 'portal_url']),
            $response->header(BillingWarning::ACTION_HEADER),
        ]);

        $billingStatus = self::firstNonEmpty([
            $response->header(BillingWarning::STATUS_HEADER),
            self::nestedString($body, ['billing_warning', 'status']),
        ]);

        return new self(
            message: $message,
            responseBody: $body,
            checkoutUrl: $checkoutUrl,
            creditPackCheckoutUrl: $creditPackCheckoutUrl,
            upgradeUrl: $upgradeUrl,
            portalUrl: $portalUrl,
            billingWarningStatus: $billingStatus,
        );
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function getCreditPackCheckoutUrl(): ?string
    {
        return $this->creditPackCheckoutUrl;
    }

    public function getUpgradeUrl(): ?string
    {
        return $this->upgradeUrl;
    }

    public function getPortalUrl(): ?string
    {
        return $this->portalUrl;
    }

    public function getBillingWarningStatus(): ?string
    {
        return $this->billingWarningStatus;
    }

    private static function formatMessage(
        string $message,
        ?string $checkoutUrl,
        ?string $creditPackCheckoutUrl,
        ?string $upgradeUrl,
        ?string $portalUrl,
    ): string {
        $links = [];
        $seen = [];

        $candidates = [
            'Checkout' => $checkoutUrl,
            'Credit pack' => $creditPackCheckoutUrl,
            'Upgrade' => $upgradeUrl,
            'Billing portal' => $portalUrl,
        ];

        foreach ($candidates as $label => $url) {
            if ($url === null || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $links[] = $label . ': ' . $url;
        }

        if ($links === []) {
            $links[] = 'Pricing: ' . self::DEFAULT_UPGRADE_URL;
        }

        return rtrim($message, '. ') . '. ' . implode(' | ', $links);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $path
     */
    private static function nestedString(array $data, array $path): ?string
    {
        $cursor = $data;
        foreach ($path as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return is_string($cursor) && trim($cursor) !== '' ? trim($cursor) : null;
    }

    /**
     * @param list<string|null> $candidates
     */
    private static function firstUrl(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && preg_match('#^https?://#i', trim($candidate)) === 1) {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * @param list<string|null> $candidates
     */
    private static function firstNonEmpty(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
