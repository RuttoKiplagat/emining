<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class Money
{
    public const SCALE = 2;

    public static function normalize(int|float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
                return bcadd($trimmed, '0.00', self::SCALE);
            }
            if (! is_numeric($trimmed)) {
                throw new InvalidArgumentException("Invalid monetary amount: {$value}");
            }
            $value = $trimmed;
        }

        return bcadd(number_format((float) $value, 2, '.', ''), '0.00', self::SCALE);
    }

    public static function fromDecimalString(string|int|float|null $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
                throw new InvalidArgumentException("Invalid monetary amount: {$value}");
            }

            return bcadd($trimmed, '0.00', self::SCALE);
        }

        return bcadd(number_format((float) $value, self::SCALE, '.', ''), '0.00', self::SCALE);
    }

    public static function add(string|int|float|null $a, string|int|float|null $b): string
    {
        return bcadd(self::fromDecimalString($a), self::fromDecimalString($b), self::SCALE);
    }

    public static function sub(string|int|float|null $a, string|int|float|null $b): string
    {
        return bcsub(self::fromDecimalString($a), self::fromDecimalString($b), self::SCALE);
    }

    public static function mul(string|int|float|null $amount, int|string|float $qty): string
    {
        $qtyStr = is_int($qty) ? (string) $qty : trim((string) $qty);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $qtyStr)) {
            throw new InvalidArgumentException("Invalid quantity multiplier: {$qtyStr}");
        }

        return bcmul(self::fromDecimalString($amount), $qtyStr, self::SCALE);
    }

    public static function compare(string|int|float|null $a, string|int|float|null $b): int
    {
        return bccomp(self::fromDecimalString($a), self::fromDecimalString($b), self::SCALE);
    }

    public static function maxZero(string|int|float|null $a): string
    {
        $norm = self::fromDecimalString($a);

        return bccomp($norm, '0.00', self::SCALE) >= 0 ? $norm : '0.00';
    }

    public static function min(string|int|float|null $a, string|int|float|null $b): string
    {
        $left = self::fromDecimalString($a);
        $right = self::fromDecimalString($b);

        return bccomp($left, $right, self::SCALE) <= 0 ? $left : $right;
    }

    public static function isPositive(string|int|float|null $a): bool
    {
        return self::compare($a, '0.00') > 0;
    }

    public static function isNegative(string|int|float|null $a): bool
    {
        return self::compare($a, '0.00') < 0;
    }

    public static function toFloat(string|int|float|null $a): float
    {
        return (float) self::fromDecimalString($a);
    }
}
