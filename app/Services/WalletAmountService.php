<?php

namespace App\Services;

use InvalidArgumentException;
use OverflowException;

class WalletAmountService
{
    /** @var array<string, int> */
    private const ASSET_SCALES = [
        'NGN' => 2,
        'FADA' => 6,
    ];

    public function scale(string $assetCode): int
    {
        $scale = self::ASSET_SCALES[strtoupper(trim($assetCode))] ?? null;

        if ($scale === null) {
            throw new InvalidArgumentException('The wallet asset is not supported.');
        }

        return $scale;
    }

    public function parseMinorAmount(mixed $value): int
    {
        if (! is_int($value) && ! is_string($value)) {
            throw new InvalidArgumentException('The amount must be provided in integer minor units.');
        }

        $amount = (string) $value;
        if (! preg_match('/\A[1-9]\d{0,18}\z/D', $amount)) {
            throw new InvalidArgumentException('The amount must be a positive integer in minor units.');
        }

        $parsedAmount = filter_var($amount, FILTER_VALIDATE_INT);
        if (! is_int($parsedAmount) || $parsedAmount < 1) {
            throw new OverflowException('The amount exceeds the supported integer range.');
        }

        return $parsedAmount;
    }

    /**
     * Convert a decimal amount to integer asset units without using floating point.
     */
    public function toMinorUnits(string $assetCode, string|int $amount, bool $allowZero = false): int
    {
        $scale = $this->scale($assetCode);
        $amount = trim((string) $amount);

        if (! preg_match('/\A\d+(?:\.\d{1,18})?\z/D', $amount)) {
            throw new InvalidArgumentException('The amount is not a valid decimal value.');
        }

        [$wholePart, $fractionPart] = array_pad(explode('.', $amount, 2), 2, '');
        $fractionPart = rtrim($fractionPart, '0');
        if (strlen($fractionPart) > $scale) {
            throw new InvalidArgumentException('The amount has more decimal places than this asset supports.');
        }

        $wholePart = ltrim($wholePart, '0') ?: '0';
        $factor = 10 ** $scale;
        $maximumWholePart = (string) intdiv(PHP_INT_MAX, $factor);

        if (
            strlen($wholePart) > strlen($maximumWholePart)
            || (strlen($wholePart) === strlen($maximumWholePart) && strcmp($wholePart, $maximumWholePart) > 0)
        ) {
            throw new OverflowException('The amount exceeds the supported integer range.');
        }

        $wholeMinorUnits = (int) $wholePart * $factor;
        $fractionMinorUnits = (int) str_pad($fractionPart, $scale, '0');

        if ($fractionMinorUnits > PHP_INT_MAX - $wholeMinorUnits) {
            throw new OverflowException('The amount exceeds the supported integer range.');
        }

        $minorUnits = $wholeMinorUnits + $fractionMinorUnits;
        if ($minorUnits < 1 && ! $allowZero) {
            throw new InvalidArgumentException('The amount must be greater than zero.');
        }

        return $minorUnits;
    }

    public function fromMinorUnits(string $assetCode, int $minorUnits): string
    {
        if ($minorUnits < 0) {
            throw new InvalidArgumentException('Wallet amounts cannot be negative.');
        }

        $scale = $this->scale($assetCode);
        $factor = 10 ** $scale;

        return intdiv($minorUnits, $factor).'.'.str_pad((string) ($minorUnits % $factor), $scale, '0', STR_PAD_LEFT);
    }
}
