<?php

namespace App\Services;

use InvalidArgumentException;
use OverflowException;

class WalletFeeCalculator
{
    private const int SERVICE_FEE_BASIS_POINTS = 75;

    private const int VAT_BASIS_POINTS = 750;

    private const int FLAT_FEE_MINOR_UNITS = 300;

    private const int BASIS_POINT_DENOMINATOR = 10_000;

    public function serviceFeeMinorUnits(int $principalMinorUnits): int
    {
        if ($principalMinorUnits < 1) {
            throw new InvalidArgumentException('The transaction principal must be positive.');
        }

        if ($principalMinorUnits > intdiv(PHP_INT_MAX - intdiv(self::BASIS_POINT_DENOMINATOR, 2), self::SERVICE_FEE_BASIS_POINTS)) {
            throw new OverflowException('The transaction fee exceeds the supported amount.');
        }

        $percentageFee = intdiv(
            ($principalMinorUnits * self::SERVICE_FEE_BASIS_POINTS) + intdiv(self::BASIS_POINT_DENOMINATOR, 2),
            self::BASIS_POINT_DENOMINATOR,
        );

        return $this->add($percentageFee, self::FLAT_FEE_MINOR_UNITS);
    }

    public function vatMinorUnits(int $taxableFeeMinorUnits): int
    {
        if ($taxableFeeMinorUnits < 0) {
            throw new InvalidArgumentException('The taxable fee cannot be negative.');
        }

        if ($taxableFeeMinorUnits > intdiv(PHP_INT_MAX - intdiv(self::BASIS_POINT_DENOMINATOR, 2), self::VAT_BASIS_POINTS)) {
            throw new OverflowException('The VAT amount exceeds the supported amount.');
        }

        return intdiv(
            ($taxableFeeMinorUnits * self::VAT_BASIS_POINTS) + intdiv(self::BASIS_POINT_DENOMINATOR, 2),
            self::BASIS_POINT_DENOMINATOR,
        );
    }

    public function totalMinorUnits(int ...$amounts): int
    {
        return $this->add(...$amounts);
    }

    private function add(int ...$amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            if ($amount < 0 || $total > PHP_INT_MAX - $amount) {
                throw new OverflowException('The wallet transaction total exceeds the supported range.');
            }

            $total += $amount;
        }

        return $total;
    }
}
