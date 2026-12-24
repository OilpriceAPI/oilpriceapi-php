<?php

declare(strict_types=1);

namespace OilPriceAPI\Tests;

use DateTimeImmutable;
use DateTimeZone;
use OilPriceAPI\Client;
use OilPriceAPI\Exception\ApiException;
use OilPriceAPI\Http\HttpResponse;
use OilPriceAPI\Http\HttpTransport;
use OilPriceAPI\Price;
use PHPUnit\Framework\TestCase;

final class EndpointsAndAsOfTest extends TestCase
{
    public function testGetBatchPricesSendsPostJsonPayload(): void
    {
        $transport = new MockTransport();
        $transport->queue(200, [
            'status' => 'success',
            'data' => [
                'prices' => [
                    ['code' => 'BRENT_CRUDE_USD', 'price' => 72.10, 'currency' => 'USD', 'updated_at' => '2026-09-15T12:00:00Z'],
                    ['code' => 'WTI_USD', 'price' => 68.40, 'currency' => 'USD', 'updated_at' => '2026-09-15T12:00:00Z'],
                    ['code' => 'DIESEL_RETAIL_USD', 'price' => 3.79, 'currency' => 'USD', 'updated_at' => '2026-09-15T12:00:00Z'],
                ],
                'meta' => ['requested' => 3, 'returned' => 3],
            ],
        ]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);
        $prices = $client->getBatchPrices(['BRENT_CRUDE_USD', 'WTI_USD', 'DIESEL_RETAIL_USD']);

        $this->assertCount(3, $prices);
        $this->assertContainsOnlyInstancesOf(Price::class, $prices);
        $this->assertSame('DIESEL_RETAIL_USD', $prices[2]->code);

        $req = $transport->requests[0];
        $this->assertSame('POST', $req['method']);
        $this->assertSame('https://api.oilpriceapi.com/v1/prices/batch', $req['url']);
        $this->assertSame('application/json', $req['headers']['Content-Type']);
        $this->assertSame(
            ['codes' => ['BRENT_CRUDE_USD', 'WTI_USD', 'DIESEL_RETAIL_USD']],
            json_decode((string) $req['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testGetBatchPricesFallsBackToMultiGetOnLegacyHttpTransport(): void
    {
        $capturedUrl = null;
        $legacyTransport = new class ($capturedUrl) implements HttpTransport {
            public function __construct(private ?string &$capturedUrl)
            {
            }

            public function request(string $method, string $url, array $headers, float $timeout): HttpResponse
            {
                $this->capturedUrl = $url;

                return new HttpResponse(200, [], json_encode([
                    'status' => 'success',
                    'data' => [
                        'prices' => [
                            ['code' => 'BRENT_CRUDE_USD', 'price' => 72.10, 'currency' => 'USD'],
                            ['code' => 'WTI_USD', 'price' => 68.40, 'currency' => 'USD'],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));
            }
        };

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $legacyTransport);
        $prices = $client->getBatchPrices(['BRENT_CRUDE_USD', 'WTI_USD']);

        $this->assertCount(2, $prices);
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/prices/multi?codes=BRENT_CRUDE_USD%2CWTI_USD',
            $capturedUrl,
        );
    }

    public function testGetBatchPricesValidatesEmptyAndOverLimit(): void
    {
        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: new MockTransport());

        try {
            $client->getBatchPrices([]);
            $this->fail('Expected ApiException for empty codes');
        } catch (ApiException $e) {
            $this->assertStringContainsString('at least one', $e->getMessage());
        }

        $tooMany = array_map(static fn (int $i): string => 'CODE_' . $i, range(1, 51));
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('at most 50');
        $client->getBatchPrices($tooMany);
    }

    public function testHistoricalMethodsSupportPointInTimeAsOfParameter(): void
    {
        $transport = new MockTransport();
        $envelope = [
            'status' => 'success',
            'data' => [
                'prices' => [
                    ['code' => 'DIESEL_RETAIL_USD', 'price' => 3.65, 'currency' => 'USD', 'created_at' => '2026-06-10T00:00:00Z'],
                ],
            ],
        ];
        for ($i = 0; $i < 4; $i++) {
            $transport->queue(200, $envelope);
        }

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);

        // DateTimeImmutable with non-UTC offset should normalize to UTC ISO-8601.
        $dt = new DateTimeImmutable('2026-06-15T08:00:00-04:00', new DateTimeZone('-04:00'));
        $client->pastDay('DIESEL_RETAIL_USD', asOf: $dt);
        $client->pastWeek('DIESEL_RETAIL_USD', asOf: '2026-06-15T12:00:00Z');
        $client->pastMonth('DIESEL_RETAIL_USD', asOf: '2026-06-15');
        $client->pastYear('DIESEL_RETAIL_USD', asOf: $dt);

        $this->assertSame(
            'https://api.oilpriceapi.com/v1/prices/past_day?by_code=DIESEL_RETAIL_USD&as_of=2026-06-15T12%3A00%3A00%2B00%3A00',
            $transport->requests[0]['url'],
        );
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/prices/past_week?by_code=DIESEL_RETAIL_USD&as_of=2026-06-15T12%3A00%3A00Z',
            $transport->requests[1]['url'],
        );
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/prices/past_month?by_code=DIESEL_RETAIL_USD&as_of=2026-06-15',
            $transport->requests[2]['url'],
        );
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/prices/past_year?by_code=DIESEL_RETAIL_USD&as_of=2026-06-15T12%3A00%3A00%2B00%3A00',
            $transport->requests[3]['url'],
        );
    }

    public function testBunkerMarineFuelWrappers(): void
    {
        $transport = new MockTransport();
        $transport
            ->queue(200, ['status' => 'success', 'data' => ['ports' => ['SGSIN' => ['VLSFO' => 580.5]]]])
            ->queue(200, ['status' => 'success', 'data' => ['port' => 'SGSIN', 'grade' => 'MGO', 'price' => 712.5]])
            ->queue(200, ['status' => 'success', 'data' => ['comparison' => []]])
            ->queue(200, ['status' => 'success', 'data' => ['spread' => -18.5]]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);

        $all = $client->getBunkerFuels(ports: ['sgsin', 'nlrtm'], grade: 'vlsfo');
        $this->assertArrayHasKey('ports', $all);
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/bunker-fuels/all?ports=SGSIN%2CNLRTM&grade=VLSFO',
            $transport->requests[0]['url'],
        );

        $port = $client->getBunkerFuelByPort('sgsin', grade: 'MGO');
        $this->assertSame(712.5, $port['price']);
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/bunker-fuels/ports/SGSIN?grade=MGO',
            $transport->requests[1]['url'],
        );

        $client->compareBunkerPorts(['SGSIN', 'NLRTM'], grade: 'IFO380');
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/bunker-fuels/compare?ports=SGSIN%2CNLRTM&grade=IFO380',
            $transport->requests[2]['url'],
        );

        $spread = $client->getBunkerPortSpreads('SGSIN', 'NLRTM', grade: 'VLSFO');
        $this->assertSame(-18.5, $spread['spread']);
        $this->assertSame(
            'https://api.oilpriceapi.com/v1/bunker-fuels/spreads/ports?from=SGSIN&to=NLRTM&grade=VLSFO',
            $transport->requests[3]['url'],
        );
    }

    public function testRigCountsDrillingIntelligenceAndWellProductionWrappers(): void
    {
        $transport = new MockTransport();
        for ($i = 0; $i < 8; $i++) {
            $transport->queue(200, ['status' => 'success', 'data' => ['ok' => true, 'step' => $i]]);
        }

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);

        $client->getRigCounts('US_RIG_COUNT', ['per_page' => 25]);
        $client->getLatestRigCounts('6months');
        $client->getRigCountSummary();
        $client->getDrillingIntelligence('frac-spreads', ['days' => 30]);
        $client->getWellProductionSummary();
        $client->getWellProductionByState('tx', startDate: '2026-01-01', endDate: '2026-06-01');
        $client->getWellProductionByApiNumber('42-123-45678');
        $client->getWellProductionTopProducers(limit: 10, months: 6);

        $expectedUrls = [
            'https://api.oilpriceapi.com/v1/rig-counts?per_page=25&by_code=US_RIG_COUNT',
            'https://api.oilpriceapi.com/v1/rig-counts/latest?period=6months',
            'https://api.oilpriceapi.com/v1/rig-counts/summary',
            'https://api.oilpriceapi.com/v1/drilling-intelligence/frac-spreads?days=30',
            'https://api.oilpriceapi.com/v1/well-production/summary',
            'https://api.oilpriceapi.com/v1/well-production/states/TX?start_date=2026-01-01&end_date=2026-06-01',
            'https://api.oilpriceapi.com/v1/well-production/wells/4212345678',
            'https://api.oilpriceapi.com/v1/well-production/top-producers?limit=10&months=6',
        ];

        foreach ($expectedUrls as $idx => $url) {
            $this->assertSame($url, $transport->requests[$idx]['url']);
        }
    }

    public function testRawPostSendsJsonPayload(): void
    {
        $transport = new MockTransport();
        $transport->queue(200, ['status' => 'success', 'data' => ['stations' => []]]);

        $client = new Client(apiKey: 'test_key', maxRetries: 0, transport: $transport);
        $envelope = $client->raw()->post('/v1/diesel-prices/stations', ['lat' => 30.2672, 'lng' => -97.7431]);

        $this->assertSame('success', $envelope['status']);
        $this->assertSame('POST', $transport->requests[0]['method']);
        $this->assertSame('https://api.oilpriceapi.com/v1/diesel-prices/stations', $transport->requests[0]['url']);
        $this->assertSame(
            ['lat' => 30.2672, 'lng' => -97.7431],
            json_decode((string) $transport->requests[0]['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }
}
