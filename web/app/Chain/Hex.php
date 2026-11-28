<?php

namespace App\Chain;

use InvalidArgumentException;
use kornrunner\Keccak;

/** Conversions between Ethereum's hex encodings and PHP strings. */
final class Hex
{
    public static function keccak(string $binaryOrText): string
    {
        return '0x'.Keccak::hash($binaryOrText, 256);
    }

    /** keccak256 of the bytes a hex string encodes, e.g. of a bytes32 value. */
    public static function keccakBytes(string $hex): string
    {
        return self::keccak((string) hex2bin(self::strip($hex)));
    }

    /** First four bytes of keccak256 of a function signature. */
    public static function selector(string $signature): string
    {
        return substr(self::keccak($signature), 0, 10);
    }

    public static function strip(string $hex): string
    {
        return str_starts_with($hex, '0x') ? substr($hex, 2) : $hex;
    }

    public static function isAddress(string $value): bool
    {
        return (bool) preg_match('/^0x[0-9a-fA-F]{40}$/', $value);
    }

    public static function address(string $value): string
    {
        if (! self::isAddress($value)) {
            throw new InvalidArgumentException("not an address: {$value}");
        }

        return strtolower($value);
    }

    /** Address from the last 20 bytes of a 32-byte word (as in indexed event topics). */
    public static function addressFromWord(string $word): string
    {
        return '0x'.substr(self::strip($word), -40);
    }

    /** Hex quantity to a decimal string, exact for any uint256. */
    public static function toDecimal(string $hex): string
    {
        $digits = ltrim(self::strip($hex), '0');

        return $digits === '' ? '0' : gmp_strval(gmp_init($digits, 16), 10);
    }

    public static function toInt(string $hex): int
    {
        return (int) self::toDecimal($hex);
    }

    public static function fromInt(int|string $value): string
    {
        return '0x'.gmp_strval(gmp_init((string) $value, 10), 16);
    }

    /** Words of ABI-encoded data (32 bytes each, without 0x). @return list<string> */
    public static function words(string $hex): array
    {
        $data = self::strip($hex);

        return $data === '' ? [] : str_split($data, 64);
    }

    /** The 0x-prefixed 32-byte value of a word. */
    public static function bytes32(string $word): string
    {
        return '0x'.str_pad(self::strip($word), 64, '0', STR_PAD_LEFT);
    }

    /**
     * Decodes a dynamic uint256[] (or uint16[] etc.) return value that starts at word `$head`.
     *
     * @param  list<string>  $words
     * @return list<string> decimal strings
     */
    public static function decodeUintArray(array $words, int $head = 0): array
    {
        $offset = intdiv(self::toInt($words[$head]), 32);
        $length = self::toInt($words[$offset]);
        $items = [];
        for ($i = 1; $i <= $length; $i++) {
            $items[] = self::toDecimal($words[$offset + $i]);
        }

        return $items;
    }

    /** ABI encoding of one static argument as a 32-byte word. */
    public static function word(string $value, string $type): string
    {
        return match ($type) {
            'address' => str_pad(self::strip(self::address($value)), 64, '0', STR_PAD_LEFT),
            'bytes32' => str_pad(self::strip($value), 64, '0', STR_PAD_RIGHT),
            'uint256' => str_pad(gmp_strval(gmp_init($value, 10), 16), 64, '0', STR_PAD_LEFT),
            default => throw new InvalidArgumentException("unsupported ABI type {$type}"),
        };
    }

    /**
     * Calldata for a function call, e.g. encodeCall('fund(uint256,uint256)', [3, '1000000']).
     * Supports static arguments and dynamic uint256[] arrays.
     */
    public static function encodeCall(string $signature, array $args): string
    {
        preg_match('/\((.*)\)/', $signature, $match);
        $types = $match[1] === '' ? [] : explode(',', $match[1]);
        $head = '';
        $tail = '';
        foreach ($types as $i => $type) {
            if ($type === 'uint256[]') {
                $head .= self::word((string) (count($types) * 32 + strlen($tail) / 2), 'uint256');
                $tail .= self::word((string) count($args[$i]), 'uint256');
                foreach ($args[$i] as $item) {
                    $tail .= self::word((string) $item, 'uint256');
                }
            } else {
                $head .= self::word((string) $args[$i], $type);
            }
        }

        return self::selector($signature).$head.$tail;
    }
}
