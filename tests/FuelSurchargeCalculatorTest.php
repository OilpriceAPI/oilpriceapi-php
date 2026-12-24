<?php

declare(strict_types=1);

namespace OilPriceAPI\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\FuelSurchargeCalculator;
use OilPriceAPI\FuelSurchargeReceipt;
use OilPriceAPI\Price;
use OilPriceAPI\SignatureReceipt;
use PHPUnit\Framework\TestCase;

final class FuelSurchargeCalculatorTest extends TestCase
{
    public function testPerMileMpgCalculationAndAuditReceipt(): void
    {
        $diesel = new Price(
            code: FuelSurchargeCalculator::DIESEL_NATIONAL,
            price: 3.80,
            currency: 'USD',
            updatedAt: new DateTimeImmutable('2026-09-14T16:00:00Z'),
            source: 'eia',
            unit: 'gallon',
        );

        $sigReceipt = new SignatureReceipt(
            keyId: 'opa-ed25519-2026-v1',
            algorithm: 'Ed25519',
            timestamp: '2026-09-14T16:05:00Z',
            contentSha256: str_repeat('a', 64),
            signature: 'v1=test_sig',
            rawBody: '{}',
        );

        // (3.80 - 1.25) / 6.0 = 0.4250 / mile; 800 miles -> $340.00; $340 / $2000 = 17.0%
        $receipt = FuelSurchargeCalculator::perMile(
            dieselPrice: $diesel,
            basePeg: 1.25,
            mpg: 6.0,
            miles: 800.0,
            linehaulAmount: 2000.0,
            signatureReceipt: $sigReceipt,
        );

        $this->assertSame(0.425, $receipt->surchargePerMile);
        $this->assertSame(340.0, $receipt->totalSurcharge);
        $this->assertSame(17.0, $receipt->surchargePercent);
        $this->assertSame('eia', $receipt->source);
        $this->assertSame('2026-09-14T16:00:00+00:00', $receipt->priceTimestamp);
        $this->assertTrue($receipt->isCryptographicallySigned());

        $decoded = json_decode($receipt->toJson(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('DIESEL_RETAIL_USD', $decoded['commodity_code']);
        $this->assertSame('opa-ed25519-2026-v1', $decoded['signature_receipt']['key_id']);
        $this->assertSame(0.425, $decoded['surcharge_per_mile']);
    }

    public function testPerMileAtOrBelowBasePegReturnsZeroSurcharge(): void
    {
        $diesel = new Price(code: 'DIESEL_RETAIL_USD', price: 1.20, currency: 'USD');

        $receipt = FuelSurchargeCalculator::perMile($diesel, basePeg: 1.25, mpg: 6.0, miles: 500.0);

        $this->assertSame(0.0, $receipt->surchargePerMile);
        $this->assertSame(0.0, $receipt->totalSurcharge);
    }

    public function testStepTableHandlesExactFloatBoundaryCleanly(): void
    {
        // Classic IEEE-754 boundary: (3.85 - 1.25) / 0.05 = 51.99999999999999 without epsilon.
        $diesel = new Price(code: 'DIESEL_RETAIL_USD', price: 3.85, currency: 'USD');

        $receipt = FuelSurchargeCalculator::fromStepTable(
            dieselPrice: $diesel,
            basePeg: 1.25,
            stepIncrement: 0.05,
            percentPerStep: 0.5,
            basePercent: 0.0,
            linehaulAmount: 1000.0,
            miles: 500.0,
        );

        // 52 steps * 0.5% = 26.0% -> $260.00 on $1000 linehaul -> $0.52/mile
        $this->assertSame(26.0, $receipt->surchargePercent);
        $this->assertSame(260.0, $receipt->totalSurcharge);
        $this->assertSame(0.52, $receipt->surchargePerMile);
    }

    public function testBracketTableMatchesExactCarrierSchedule(): void
    {
        $diesel = new Price(code: 'DIESEL_RETAIL_WEST_COAST_USD', price: 4.32, currency: 'USD');

        $receipt = FuelSurchargeCalculator::fromBrackets(
            dieselPrice: $diesel,
            brackets: [
                ['min' => 3.50, 'max' => 3.999, 'percent' => 22.0],
                ['min' => 4.00, 'max' => 4.499, 'percent' => 25.5],
                ['min' => 4.50, 'max' => null, 'percent' => 29.0],
            ],
            linehaulAmount: 1500.0,
        );

        $this->assertSame(25.5, $receipt->surchargePercent);
        $this->assertSame(382.5, $receipt->totalSurcharge);
        $this->assertSame(FuelSurchargeCalculator::FORMULA_BRACKET_TABLE, $receipt->formula);
    }

    public function testInvalidNumericInputsThrowInvalidArgumentException(): void
    {
        $diesel = new Price(code: 'DIESEL_RETAIL_USD', price: 3.80, currency: 'USD');

        $this->expectException(InvalidArgumentException::class);
        FuelSurchargeCalculator::perMile($diesel, basePeg: 1.25, mpg: 0.0);
    }

    public function testClientDieselHelpersAndSignedFuelSurchargeWorkflow(): void
    {
        $transport = new MockTransport();
        $rawBody = json_encode([
            'status' => 'success',
            'data' => [
                'code' => 'DIESEL_RETAIL_GULF_COAST_USD',
                'price' => 3.65,
                'currency' => 'USD',
                'source' => 'eia',
                'created_at' => '2026-09-14T16:00:00Z',
            ],
        ], JSON_THROW_ON_ERROR);

        $transport
            ->queueRaw(200, $rawBody, [
                'X-OilPriceAPI-Key-Id' => 'opa-ed25519-2026-v1',
                'X-OilPriceAPI-Signature-Algorithm' => 'Ed25519',
                'X-OilPriceAPI-Signature-Timestamp' => '2026-09-14T16:00:05Z',
                'X-OilPriceAPI-Content-SHA256' => hash('sha256', $rawBody),
                'X-OilPriceAPI-Signature' => 'v1=abc123',
            ])
            ->queue(200, ['status' => 'success', 'data' => ['state' => 'TX', 'price' => 3.55]])
            ->queue(200, ['status' => 'success', 'data' => ['zip' => '94102', 'price' => 4.89]])
            ->queue(200, ['status' => 'success', 'data' => ['month' => '2026-08', 'average_price' => 3.71]]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);

        $fsc = $client->calculateFuelSurchargePerMile(
            basePeg: 1.25,
            mpg: 6.0,
            padd: 'PADD3',
            miles: 1000.0,
        );

        $this->assertInstanceOf(FuelSurchargeReceipt::class, $fsc);
        $this->assertSame('DIESEL_RETAIL_GULF_COAST_USD', $fsc->commodityCode);
        $this->assertSame(0.4, $fsc->surchargePerMile);
        $this->assertSame(400.0, $fsc->totalSurcharge);
        $this->assertTrue($fsc->isCryptographicallySigned());
        $this->assertSame('opa-ed25519-2026-v1', $fsc->signatureReceipt?->keyId);
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/prices/latest?by_code=DIESEL_RETAIL_GULF_COAST_USD',
            $transport->requests[0]['url'],
        );

        $tx = $client->getDieselPriceByState('tx');
        $this->assertSame(3.55, $tx['price']);
        $this->assertSame('https://api.oilpriceapi.com/v1/diesel-prices?state=TX', $transport->requests[1]['url']);

        $zip = $client->getDieselPriceByZip('94102');
        $this->assertSame(4.89, $zip['price']);
        $this->assertSame('https://api.oilpriceapi.com/v1/diesel-prices?zip=94102', $transport->requests[2]['url']);

        $monthly = $client->getDieselMonthlyAverage('2026-08');
        $this->assertSame(3.71, $monthly['average_price']);
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/diesel-prices/monthly-average?month=2026-08',
            $transport->requests[3]['url'],
        );
    }

    public function testInvalidDieselRegionThrowsApiException(): void
    {
        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: new MockTransport());

        $this->expectException(ApiException::class);
        $client->getUsDieselPrice('PADD99');
    }
}
