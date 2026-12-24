<?php

declare(strict_types=1);

namespace OilPriceAPI;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pure, zero-dependency Fuel Surcharge (FSC) calculator for Freight TMS,
 * Logistics ERP, and WooCommerce/shipping invoice workflows.
 *
 * Combines a live or historical DOE/EIA diesel {@see Price} with a carrier's
 * base peg and MPG or step-table schedule to produce an audit-ready
 * {@see FuelSurchargeReceipt} carrying the source timestamp and optional
 * Ed25519 {@see SignatureReceipt}.
 */
final class FuelSurchargeCalculator
{
    public const DIESEL_NATIONAL = 'DIESEL_RETAIL_USD';
    public const DIESEL_PADD1_EAST_COAST = 'DIESEL_RETAIL_EAST_COAST_USD';
    public const DIESEL_PADD2_MIDWEST = 'DIESEL_RETAIL_MIDWEST_USD';
    public const DIESEL_PADD3_GULF_COAST = 'DIESEL_RETAIL_GULF_COAST_USD';
    public const DIESEL_PADD4_ROCKY_MOUNTAIN = 'DIESEL_RETAIL_ROCKY_MOUNTAIN_USD';
    public const DIESEL_PADD5_WEST_COAST = 'DIESEL_RETAIL_WEST_COAST_USD';
    public const DIESEL_CALIFORNIA = 'DIESEL_RETAIL_CALIFORNIA_USD';

    public const FORMULA_PER_MILE_MPG = 'per_mile_mpg';
    public const FORMULA_STEP_TABLE = 'step_table';
    public const FORMULA_BRACKET_TABLE = 'bracket_table';

    /** @var array<int|string, string> */
    private const PADD_REGION_MAP = [
        'NATIONAL' => self::DIESEL_NATIONAL,
        'US' => self::DIESEL_NATIONAL,
        'PADD1' => self::DIESEL_PADD1_EAST_COAST,
        'PADD_1' => self::DIESEL_PADD1_EAST_COAST,
        '1' => self::DIESEL_PADD1_EAST_COAST,
        'EAST_COAST' => self::DIESEL_PADD1_EAST_COAST,
        'PADD2' => self::DIESEL_PADD2_MIDWEST,
        'PADD_2' => self::DIESEL_PADD2_MIDWEST,
        '2' => self::DIESEL_PADD2_MIDWEST,
        'MIDWEST' => self::DIESEL_PADD2_MIDWEST,
        'PADD3' => self::DIESEL_PADD3_GULF_COAST,
        'PADD_3' => self::DIESEL_PADD3_GULF_COAST,
        '3' => self::DIESEL_PADD3_GULF_COAST,
        'GULF_COAST' => self::DIESEL_PADD3_GULF_COAST,
        'PADD4' => self::DIESEL_PADD4_ROCKY_MOUNTAIN,
        'PADD_4' => self::DIESEL_PADD4_ROCKY_MOUNTAIN,
        '4' => self::DIESEL_PADD4_ROCKY_MOUNTAIN,
        'ROCKY_MOUNTAIN' => self::DIESEL_PADD4_ROCKY_MOUNTAIN,
        'ROCKIES' => self::DIESEL_PADD4_ROCKY_MOUNTAIN,
        'PADD5' => self::DIESEL_PADD5_WEST_COAST,
        'PADD_5' => self::DIESEL_PADD5_WEST_COAST,
        '5' => self::DIESEL_PADD5_WEST_COAST,
        'WEST_COAST' => self::DIESEL_PADD5_WEST_COAST,
        'CA' => self::DIESEL_CALIFORNIA,
        'CALIFORNIA' => self::DIESEL_CALIFORNIA,
    ];

    /**
     * Resolve a regional PADD alias (or null for US National) to its canonical
     * OilPriceAPI EIA diesel commodity code.
     *
     * @throws InvalidArgumentException when the region alias is unrecognized
     */
    public static function resolveDieselCode(?string $padd = null): string
    {
        if ($padd === null || trim($padd) === '') {
            return self::DIESEL_NATIONAL;
        }

        $normalized = strtoupper(str_replace([' ', '-'], '_', trim($padd)));
        if (isset(self::PADD_REGION_MAP[$normalized])) {
            return self::PADD_REGION_MAP[$normalized];
        }

        // Also allow passing an exact catalogue code directly.
        if (in_array($normalized, self::PADD_REGION_MAP, true)) {
            return $normalized;
        }

        throw new InvalidArgumentException(sprintf(
            'Unsupported US diesel region %s. Use null/national, PADD1..PADD5 (or 1..5), '
            . 'east_coast, midwest, gulf_coast, rocky_mountain, west_coast, or CA.',
            var_export($padd, true),
        ));
    }

    /**
     * Truckload (TL) per-mile MPG fuel surcharge calculation:
     *
     *     surcharge_per_mile = max(0, diesel_price - base_peg) / mpg
     *
     * @param Price                 $dieselPrice      Live or historical DOE/EIA diesel Price
     * @param float                 $basePeg          Contract base diesel peg (e.g. 1.25 USD/gal)
     * @param float                 $mpg              Contract fleet MPG assumption (e.g. 6.0)
     * @param float                 $miles            Optional billed lane miles for total surcharge
     * @param float                 $linehaulAmount   Optional linehaul charge to derive effective FSC %
     * @param SignatureReceipt|null $signatureReceipt Optional Ed25519 API attestation receipt
     */
    public static function perMile(
        Price $dieselPrice,
        float $basePeg,
        float $mpg,
        float $miles = 0.0,
        float $linehaulAmount = 0.0,
        ?SignatureReceipt $signatureReceipt = null,
    ): FuelSurchargeReceipt {
        self::assertNonNegative($basePeg, 'basePeg');
        self::assertPositive($mpg, 'mpg');
        self::assertNonNegative($miles, 'miles');
        self::assertNonNegative($linehaulAmount, 'linehaulAmount');

        $delta = max(0.0, $dieselPrice->price - $basePeg);
        $surchargePerMile = round($delta / $mpg, 4);
        $totalSurcharge = $miles > 0.0 ? round($surchargePerMile * $miles, 2) : null;
        $surchargePercent = ($linehaulAmount > 0.0 && $totalSurcharge !== null)
            ? round(($totalSurcharge / $linehaulAmount) * 100.0, 2)
            : null;

        return new FuelSurchargeReceipt(
            commodityCode: $dieselPrice->code,
            dieselPrice: $dieselPrice->price,
            currency: $dieselPrice->currency,
            basePeg: $basePeg,
            formula: self::FORMULA_PER_MILE_MPG,
            surchargePercent: $surchargePercent,
            surchargePerMile: $surchargePerMile,
            totalSurcharge: $totalSurcharge,
            mpg: $mpg,
            miles: $miles > 0.0 ? $miles : null,
            linehaulAmount: $linehaulAmount > 0.0 ? $linehaulAmount : null,
            source: $dieselPrice->source,
            priceTimestamp: $dieselPrice->updatedAt?->format(DateTimeInterface::ATOM),
            calculatedAt: self::nowUtc(),
            signatureReceipt: $signatureReceipt,
        );
    }

    /**
     * LTL / linear step-table percentage fuel surcharge calculation:
     *
     * For every `$stepIncrement` above `$basePeg`, adds `$percentPerStep`
     * percentage points to `$basePercent`. Uses an epsilon guard to avoid
     * IEEE 754 floor boundary drift (e.g. `(3.85 - 1.25) / 0.05 === 52`).
     *
     * @param Price                 $dieselPrice      Live or historical DOE/EIA diesel Price
     * @param float                 $basePeg          Base diesel peg (e.g. 1.25 USD/gal)
     * @param float                 $stepIncrement    Price step size (e.g. 0.05 USD/gal)
     * @param float                 $percentPerStep   FSC percentage increase per step (e.g. 0.5)
     * @param float                 $basePercent      Starting FSC % at or below base peg (default 0.0)
     * @param float                 $linehaulAmount   Optional linehaul charge for total surcharge
     * @param float                 $miles            Optional billed lane miles for effective per-mile rate
     * @param SignatureReceipt|null $signatureReceipt Optional Ed25519 API attestation receipt
     */
    public static function fromStepTable(
        Price $dieselPrice,
        float $basePeg,
        float $stepIncrement,
        float $percentPerStep,
        float $basePercent = 0.0,
        float $linehaulAmount = 0.0,
        float $miles = 0.0,
        ?SignatureReceipt $signatureReceipt = null,
    ): FuelSurchargeReceipt {
        self::assertNonNegative($basePeg, 'basePeg');
        self::assertPositive($stepIncrement, 'stepIncrement');
        self::assertNonNegative($percentPerStep, 'percentPerStep');
        self::assertNonNegative($basePercent, 'basePercent');
        self::assertNonNegative($linehaulAmount, 'linehaulAmount');
        self::assertNonNegative($miles, 'miles');

        $steps = 0;
        if ($dieselPrice->price > $basePeg) {
            $steps = (int) floor((($dieselPrice->price - $basePeg) + 1e-9) / $stepIncrement);
        }

        $surchargePercent = round($basePercent + ($steps * $percentPerStep), 4);
        $totalSurcharge = $linehaulAmount > 0.0
            ? round($linehaulAmount * ($surchargePercent / 100.0), 2)
            : null;
        $surchargePerMile = ($miles > 0.0 && $totalSurcharge !== null)
            ? round($totalSurcharge / $miles, 4)
            : null;

        return new FuelSurchargeReceipt(
            commodityCode: $dieselPrice->code,
            dieselPrice: $dieselPrice->price,
            currency: $dieselPrice->currency,
            basePeg: $basePeg,
            formula: self::FORMULA_STEP_TABLE,
            surchargePercent: $surchargePercent,
            surchargePerMile: $surchargePerMile,
            totalSurcharge: $totalSurcharge,
            mpg: null,
            miles: $miles > 0.0 ? $miles : null,
            linehaulAmount: $linehaulAmount > 0.0 ? $linehaulAmount : null,
            source: $dieselPrice->source,
            priceTimestamp: $dieselPrice->updatedAt?->format(DateTimeInterface::ATOM),
            calculatedAt: self::nowUtc(),
            signatureReceipt: $signatureReceipt,
        );
    }

    /**
     * Explicit carrier bracket-table fuel surcharge calculation.
     *
     * Each bracket must provide `'min'` (inclusive) and optional `'max'`
     * (inclusive, or null for unbounded top bracket), plus at least one of
     * `'percent'` or `'per_mile'`.
     *
     * @param Price $dieselPrice Live or historical DOE/EIA diesel Price
     * @param list<array{min: float|int, max?: float|int|null, percent?: float|int, per_mile?: float|int}> $brackets
     * @param float $linehaulAmount Optional linehaul charge
     * @param float $miles Optional billed lane miles
     * @param SignatureReceipt|null $signatureReceipt Optional Ed25519 API attestation receipt
     */
    public static function fromBrackets(
        Price $dieselPrice,
        array $brackets,
        float $linehaulAmount = 0.0,
        float $miles = 0.0,
        ?SignatureReceipt $signatureReceipt = null,
    ): FuelSurchargeReceipt {
        if ($brackets === []) {
            throw new InvalidArgumentException('brackets must contain at least one pricing tier.');
        }
        self::assertNonNegative($linehaulAmount, 'linehaulAmount');
        self::assertNonNegative($miles, 'miles');

        $matched = null;
        $lowestMin = (float) $brackets[0]['min'];
        foreach ($brackets as $bracket) {
            $min = (float) $bracket['min'];
            $max = isset($bracket['max']) ? (float) $bracket['max'] : null;

            if ($min < $lowestMin) {
                $lowestMin = $min;
            }

            if ($dieselPrice->price + 1e-9 >= $min && ($max === null || $dieselPrice->price <= $max + 1e-9)) {
                $matched = $bracket;
                break;
            }
        }

        $surchargePercent = isset($matched['percent']) ? round((float) $matched['percent'], 4) : null;
        $surchargePerMile = isset($matched['per_mile']) ? round((float) $matched['per_mile'], 4) : null;

        if ($matched === null) {
            $surchargePercent = 0.0;
            $surchargePerMile = 0.0;
        }

        $totalSurcharge = null;
        if ($surchargePerMile !== null && $miles > 0.0) {
            $totalSurcharge = round($surchargePerMile * $miles, 2);
        } elseif ($surchargePercent !== null && $linehaulAmount > 0.0) {
            $totalSurcharge = round($linehaulAmount * ($surchargePercent / 100.0), 2);
        }

        if ($surchargePerMile === null && $totalSurcharge !== null && $miles > 0.0) {
            $surchargePerMile = round($totalSurcharge / $miles, 4);
        }

        if ($surchargePercent === null && $totalSurcharge !== null && $linehaulAmount > 0.0) {
            $surchargePercent = round(($totalSurcharge / $linehaulAmount) * 100.0, 2);
        }

        return new FuelSurchargeReceipt(
            commodityCode: $dieselPrice->code,
            dieselPrice: $dieselPrice->price,
            currency: $dieselPrice->currency,
            basePeg: $lowestMin,
            formula: self::FORMULA_BRACKET_TABLE,
            surchargePercent: $surchargePercent,
            surchargePerMile: $surchargePerMile,
            totalSurcharge: $totalSurcharge,
            mpg: null,
            miles: $miles > 0.0 ? $miles : null,
            linehaulAmount: $linehaulAmount > 0.0 ? $linehaulAmount : null,
            source: $dieselPrice->source,
            priceTimestamp: $dieselPrice->updatedAt?->format(DateTimeInterface::ATOM),
            calculatedAt: self::nowUtc(),
            signatureReceipt: $signatureReceipt,
        );
    }

    private static function assertPositive(float $value, string $name): void
    {
        if (!is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException(sprintf('%s must be a finite positive number.', $name));
        }
    }

    private static function assertNonNegative(float $value, string $name): void
    {
        if (!is_finite($value) || $value < 0.0) {
            throw new InvalidArgumentException(sprintf('%s must be a finite non-negative number.', $name));
        }
    }

    private static function nowUtc(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);
    }
}
