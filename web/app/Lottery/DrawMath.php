<?php

namespace App\Lottery;

use App\Chain\Hex;

/** The contract's draw arithmetic, so any draw can be recomputed off chain. */
final class DrawMath
{
    /** keccak256(abi.encode(secret, blockHash, round)) */
    public static function seed(string $secret, string $blockHash, int $round): string
    {
        return Hex::keccakBytes(Hex::word($secret, 'bytes32').Hex::word($blockHash, 'bytes32').Hex::word((string) $round, 'uint256'));
    }

    /** uint256(keccak256(abi.encode(seed, tier))) % totalTickets */
    public static function winningTicket(string $seed, int $tier, int $totalTickets): int
    {
        $hash = Hex::keccakBytes(Hex::word($seed, 'bytes32').Hex::word((string) $tier, 'uint256'));

        return (int) gmp_strval(gmp_mod(gmp_init(Hex::strip($hash), 16), $totalTickets));
    }

    /** Prize of each tier: the pool split by basis points, the last tier taking the remainder. @return list<string> */
    public static function prizes(string $pool, array $tierBps): array
    {
        $prizes = [];
        $paid = '0';
        foreach (array_values($tierBps) as $i => $bps) {
            $prize = $i === count($tierBps) - 1 ? bcsub($pool, $paid, 0) : bcdiv(bcmul($pool, (string) $bps, 0), '10000', 0);
            $paid = bcadd($paid, $prize, 0);
            $prizes[] = $prize;
        }

        return $prizes;
    }
}
