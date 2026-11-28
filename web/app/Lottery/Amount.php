<?php

namespace App\Lottery;

use InvalidArgumentException;

/**
 * Token amounts as integer base units in decimal strings. All arithmetic is exact (bcmath);
 * floating point never touches money.
 */
final class Amount
{
    /** "25.5" with 6 decimals -> "25500000". Rejects more precision than the token has. */
    public static function toBaseUnits(string $decimal, int $decimals): string
    {
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', trim($decimal), $match)) {
            throw new InvalidArgumentException('Amounts are decimal numbers such as 25 or 25.50.');
        }
        $fraction = $match[2] ?? '';
        if (strlen(rtrim($fraction, '0')) > $decimals) {
            throw new InvalidArgumentException("At most {$decimals} decimal places are supported.");
        }
        $units = ltrim($match[1].str_pad(substr($fraction, 0, $decimals), $decimals, '0'), '0');

        return $units === '' ? '0' : $units;
    }

    /** "25500000" with 6 decimals -> "25.50" (at least two decimals, trailing zeros trimmed beyond). */
    public static function format(string $baseUnits, int $decimals): string
    {
        $padded = str_pad($baseUnits, $decimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -$decimals);
        $fraction = rtrim(substr($padded, -$decimals), '0');

        return $whole.'.'.str_pad($fraction, 2, '0');
    }

    /** Sum of values as read from the database (strings, or numbers on SQLite). */
    public static function sum(iterable $values): string
    {
        $total = '0';
        foreach ($values as $value) {
            $total = bcadd($total, self::normalize($value), 0);
        }

        return $total;
    }

    public static function normalize(int|float|string $value): string
    {
        return is_float($value) ? number_format($value, 0, '.', '') : (string) $value;
    }

    public static function add(string $a, string $b): string
    {
        return bcadd($a, $b, 0);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, 0);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, 0);
    }

    public static function isPositive(string $a): bool
    {
        return bccomp($a, '0', 0) > 0;
    }
}
