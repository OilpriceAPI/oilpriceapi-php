<?php

declare(strict_types=1);

namespace OilPriceAPI\Tests;

use OilPriceAPI\BillingWarning;
use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\Exception\PaymentRequiredException;
use PHPUnit\Framework\TestCase;

final class BillingAnd402Test extends TestCase
{
    public function test402ThrowsPaymentRequiredExceptionWithAllRecoveryUrls(): void
    {
        $transport = new MockTransport();
        $transport->queue(
            402,
            [
                'status' => 'fail',
                'error' => [
                    'code' => 'MONTHLY_QUOTA_EXCEEDED',
                    'message' => 'Monthly allowance reached.',
                ],
                'upgrade_url' => 'https://api.oilpriceapi.com/v1/upgrade/checkout?t=tok_upgrade',
                'recommended_plan' => [
                    'checkout_url' => 'https://api.oilpriceapi.com/v1/upgrade/checkout?t=tok_plan',
                ],
                'options' => [
                    'credits' => [
                        'checkout_url' => 'https://api.oilpriceapi.com/v1/credits/checkout?t=tok_credits',
                    ],
                ],
                'billing_warning' => [
                    'status' => 'payment_failed',
                    'action_url' => 'https://www.oilpriceapi.com/billing/portal',
                ],
            ],
            [
                'X-OilPriceAPI-Billing-Status' => 'payment_failed',
                'X-OilPriceAPI-Billing-Action' => 'https://www.oilpriceapi.com/billing/portal',
            ],
        );

        $receivedWarnings = [];
        $client = new Client(
            apiKey: 'test_key',
            maxRetries: 3,
            transport: $transport,
            onBillingWarning: static function (BillingWarning $w) use (&$receivedWarnings): void {
                $receivedWarnings[] = $w;
            },
        );

        try {
            $client->latest('BRENT_CRUDE_USD');
            $this->fail('Expected PaymentRequiredException');
        } catch (PaymentRequiredException $e) {
            // 100% BC: extends ApiException with statusCode === 402.
            $this->assertInstanceOf(ApiException::class, $e);
            $this->assertSame(402, $e->statusCode);
            $this->assertSame('https://api.oilpriceapi.com/v1/upgrade/checkout?t=tok_plan', $e->getCheckoutUrl());
            $this->assertSame('https://api.oilpriceapi.com/v1/credits/checkout?t=tok_credits', $e->getCreditPackCheckoutUrl());
            $this->assertSame('https://api.oilpriceapi.com/v1/upgrade/checkout?t=tok_upgrade', $e->getUpgradeUrl());
            $this->assertSame('https://www.oilpriceapi.com/billing/portal', $e->getPortalUrl());
            $this->assertSame('payment_failed', $e->getBillingWarningStatus());

            // Exception message must carry clickable recovery URLs.
            $this->assertStringContainsString('https://api.oilpriceapi.com/v1/upgrade/checkout?t=tok_plan', $e->getMessage());
            $this->assertStringContainsString('https://api.oilpriceapi.com/v1/credits/checkout?t=tok_credits', $e->getMessage());
            $this->assertStringContainsString('https://www.oilpriceapi.com/billing/portal', $e->getMessage());
        }

        // 402 must never be retried.
        $this->assertSame(1, $transport->requestCount());
        $this->assertCount(1, $receivedWarnings);
        $this->assertSame('payment_failed', $client->getLastBillingWarning()?->status);
    }

    public function test402TopLevelFlatUrlFieldsAreParsed(): void
    {
        $transport = new MockTransport();
        $transport->queue(402, [
            'message' => 'Upgrade required.',
            'checkout_url' => 'https://api.oilpriceapi.com/v1/upgrade/checkout?t=flat_checkout',
            'credit_pack_checkout_url' => 'https://api.oilpriceapi.com/v1/credits/checkout?t=flat_pack',
            'upgrade_url' => 'https://www.oilpriceapi.com/pricing',
            'portal_url' => 'https://www.oilpriceapi.com/billing/portal',
        ]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);

        try {
            $client->latest('WTI_USD');
            $this->fail('Expected PaymentRequiredException');
        } catch (PaymentRequiredException $e) {
            $this->assertSame('https://api.oilpriceapi.com/v1/upgrade/checkout?t=flat_checkout', $e->getCheckoutUrl());
            $this->assertSame('https://api.oilpriceapi.com/v1/credits/checkout?t=flat_pack', $e->getCreditPackCheckoutUrl());
            $this->assertSame('https://www.oilpriceapi.com/pricing', $e->getUpgradeUrl());
            $this->assertSame('https://www.oilpriceapi.com/billing/portal', $e->getPortalUrl());
        }
    }

    public function testProactiveBillingWarningHeadersOn2xxTriggerCallbackAndClearWhenResolved(): void
    {
        $transport = new MockTransport();
        $transport
            ->queue(
                200,
                ['status' => 'success', 'data' => ['code' => 'BRENT_CRUDE_USD', 'price' => 72.00, 'currency' => 'USD']],
                [
                    'X-OilPriceAPI-Billing-Status' => 'past_due',
                    'X-OilPriceAPI-Billing-Action' => 'https://www.oilpriceapi.com/billing/portal',
                ],
            )
            ->queue(
                200,
                ['status' => 'success', 'data' => ['code' => 'BRENT_CRUDE_USD', 'price' => 72.10, 'currency' => 'USD']],
            );

        /** @var list<BillingWarning> $warnings */
        $warnings = [];
        $client = new Client(
            apiKey: 'test_key',
            maxRetries: 0,
            transport: $transport,
            onBillingWarning: static function (BillingWarning $warning) use (&$warnings): void {
                $warnings[] = $warning;
            },
        );

        $price = $client->latest('BRENT_CRUDE_USD');
        $this->assertSame(72.00, $price->price);
        $this->assertCount(1, $warnings);
        $this->assertSame('past_due', $warnings[0]->status);
        $this->assertSame('https://www.oilpriceapi.com/billing/portal', $warnings[0]->actionUrl);
        $this->assertSame('/v1/prices/latest', $warnings[0]->path);
        $this->assertSame(200, $warnings[0]->statusCode);
        $this->assertSame('past_due', $client->getLastBillingWarning()?->status);

        // Next 2xx without warning clears getLastBillingWarning() and does not fire callback again.
        $client->latest('BRENT_CRUDE_USD');
        $this->assertNull($client->getLastBillingWarning());
        $this->assertCount(1, $warnings);
    }
}
