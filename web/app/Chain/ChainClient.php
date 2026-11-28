<?php

namespace App\Chain;

/** The chain operations the app needs; implemented over JSON-RPC, and faked in tests. */
interface ChainClient
{
    public function chainId(): int;

    public function blockNumber(): int;

    /** @return array{number: int, hash: string, timestamp: int}|null null if the chain has no such block (yet) */
    public function block(int $number): ?array;

    /**
     * Logs emitted by `$address` between two blocks (inclusive), in chain order.
     *
     * @return list<Log>
     */
    public function logs(string $address, int $fromBlock, int $toBlock): array;

    public function call(string $to, string $data): string;

    public function transactionCount(string $address): int;

    public function gasPrice(): int;

    public function sendRawTransaction(string $raw): string;

    /** @return array{status: bool, blockNumber: int}|null */
    public function receipt(string $txHash): ?array;
}
