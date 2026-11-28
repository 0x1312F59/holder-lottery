<?php

namespace App\Chain;

use RuntimeException;

/** Development-chain controls for the local demo: the clock and mining. */
final class Anvil
{
    public function __construct(private readonly JsonRpcChainClient $chain) {}

    public function now(): int
    {
        return $this->chain->block($this->chain->blockNumber())['timestamp'];
    }

    /** Mines a block at `$timestamp` (or one second after the latest, if that is later). */
    public function warpTo(int $timestamp): int
    {
        $timestamp = max($timestamp, $this->now() + 1);
        $this->chain->rpc('evm_setNextBlockTimestamp', [Hex::fromInt($timestamp)]);
        $this->mine();

        return $timestamp;
    }

    public function mine(): void
    {
        $this->chain->rpc('evm_mine');
    }

    /** Mines until every transaction has a receipt; fails if one reverted. @param list<string> $hashes */
    public function settle(array $hashes): void
    {
        for ($attempt = 0; $hashes !== [] && $attempt < 20; $attempt++) {
            $this->mine();
            foreach ($hashes as $i => $hash) {
                $receipt = $this->chain->receipt($hash);
                if ($receipt === null) {
                    continue;
                }
                if (! $receipt['status']) {
                    throw new RuntimeException("transaction {$hash} reverted");
                }
                unset($hashes[$i]);
            }
        }
        if ($hashes !== []) {
            throw new RuntimeException('transactions were not mined: '.implode(', ', $hashes));
        }
    }
}
