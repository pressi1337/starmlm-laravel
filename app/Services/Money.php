<?php

namespace App\Services;

/**
 * Exact rupee arithmetic for the Partners module (wallets, commissions).
 *
 * Every amount is a decimal STRING with exactly two places ("1499.00").
 * Nothing here ever goes through a float: bcmath does the arithmetic, so
 * 0.1 + 0.2 is 0.30 and a commission is the same paise on every server.
 *
 * Rounding is half-up at the paise (contract section 6). All amounts in this
 * module are non-negative, so "add 0.005 then truncate to 2 places" is an
 * exact half-up.
 */
class Money
{
    /** At most 8 integer digits (99,999,999.99) and at most 2 decimals, no sign. */
    public const AMOUNT_REGEX = '/^\d{1,8}(\.\d{1,2})?$/';

    /** 0..100 with at most 2 decimals. */
    public const PCT_REGEX = '/^\d{1,3}(\.\d{1,2})?$/';

    /**
     * Normalise a value that came from the database or a validated request
     * into a 2-decimal string. MySQL hands DECIMAL back as a string already;
     * SQLite (tests) may hand back an int/float, which for values that only
     * ever had 2 decimals formats exactly.
     */
    public static function of($value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }
        if (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
            return self::round($value);
        }
        if (is_int($value) || is_float($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        throw new \InvalidArgumentException('Not a money value');
    }

    /**
     * True when the raw request value is a valid positive amount: digits,
     * optional 1-2 decimals, greater than zero. Rejects negatives, "1e3",
     * "1.005", "", and anything that is not a plain number.
     */
    public static function isValidAmount($value, bool $allowZero = false): bool
    {
        $s = self::raw($value);
        if ($s === null || preg_match(self::AMOUNT_REGEX, $s) !== 1) {
            return false;
        }

        return $allowZero ? true : bccomp($s, '0', 2) === 1;
    }

    /** True for 0..100 with at most 2 decimals. */
    public static function isValidPct($value): bool
    {
        $s = self::raw($value);

        return $s !== null
            && preg_match(self::PCT_REGEX, $s) === 1
            && bccomp($s, '100', 2) <= 0;
    }

    /**
     * Request values arrive as strings, ints or (from JSON numbers) floats.
     * PHP 8 renders a float with the shortest round-tripping repr, so 74.95
     * becomes "74.95" and 1.005 stays "1.005" (and is then rejected).
     */
    public static function raw($value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $s = (string) $value;
            return str_contains($s, 'E') || str_contains($s, 'e') ? null : $s;
        }
        if (is_string($value)) {
            return trim($value);
        }

        return null;
    }

    /** Half-up to 2 places of a non-negative decimal string. */
    public static function round(string $value): string
    {
        if (bccomp($value, '0', 10) < 0) {
            return bcsub($value, '0.005', 2);
        }

        return bcadd($value, '0.005', 2);
    }

    /**
     * commission = round_half_up(amount x pct / 100, 2).
     * amount and pct both have 2 decimals, so amount x pct is exact at 4
     * places and / 100 is exact at 6; only the final rounding loses digits.
     */
    public static function commission(string $amount, string $pct): string
    {
        $product = bcmul(self::of($amount), self::of($pct), 4);

        return self::round(bcdiv($product, '100', 6));
    }

    public static function add(string $a, string $b): string
    {
        return bcadd(self::of($a), self::of($b), 2);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub(self::of($a), self::of($b), 2);
    }

    /** -1, 0 or 1. */
    public static function cmp(string $a, string $b): int
    {
        return bccomp(self::of($a), self::of($b), 2);
    }

    public static function min(string $a, string $b): string
    {
        return self::cmp($a, $b) <= 0 ? self::of($a) : self::of($b);
    }

    public static function isZero(string $a): bool
    {
        return self::cmp($a, '0') === 0;
    }
}
