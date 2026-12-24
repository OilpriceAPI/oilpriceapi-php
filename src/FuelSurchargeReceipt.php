<?php

declare(strict_types=1);

namespace OilPriceAPI;

/**
 * Audit-ready Fuel Surcharge Receipt for Freight TMS / ERP invoicing.
 *
 * Pairs the deterministic fuel surcharge calculation (per-mile rate, percentage,
 * and total surcharge) with the source DOE/EIA diesel price, observation
 * timestamp, and optional Ed25519 cryptographic {@see SignatureReceipt} so
 * billing teams can resolve shipper invoice disputes immediately.
 */
final class FuelSurchargeReceipt
{
    public function __construct(
        public readonly string $commodityCode,
        public readonly float $dieselPrice,
        public readonly string $currency,
        public readonly float $basePeg,
        public readonly string $formula,
        public readonly ?float $surchargePercent,
        public readonly ?float $surchargePerMile,
        public readonly ?float $totalSurcharge,
        public readonly ?float $mpg,
        public readonly ?float $miles,
        public readonly ?float $linehaulAmount,
        public readonly ?string $source,
        public readonly ?string $priceTimestamp,
        public readonly string $calculatedAt,
        public readonly ?SignatureReceipt $signatureReceipt = null,
    ) {
    }

    /**
     * Whether this surcharge receipt carries an Ed25519 API attestation receipt.
     */
    public function isCryptographicallySigned(): bool
    {
        return $this->signatureReceipt !== null;
    }

    /**
     * Audit-ready array suitable for ERP invoice JSON storage or PDF footers.
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $includeRawBody = false): array
    {
        return [
            'commodity_code' => $this->commodityCode,
            'diesel_price' => $this->dieselPrice,
            'currency' => $this->currency,
            'base_peg' => $this->basePeg,
            'formula' => $this->formula,
            'surcharge_percent' => $this->surchargePercent,
            'surcharge_per_mile' => $this->surchargePerMile,
            'total_surcharge' => $this->totalSurcharge,
            'mpg' => $this->mpg,
            'miles' => $this->miles,
            'linehaul_amount' => $this->linehaulAmount,
            'source' => $this->source,
            'price_timestamp' => $this->priceTimestamp,
            'calculated_at' => $this->calculatedAt,
            'signature_receipt' => $this->signatureReceipt?->toArray($includeRawBody),
        ];
    }

    /**
     * JSON-encoded audit receipt for direct invoice/database persistence.
     */
    public function toJson(bool $includeRawBody = false): string
    {
        return json_encode($this->toArray($includeRawBody), JSON_THROW_ON_ERROR);
    }
}
