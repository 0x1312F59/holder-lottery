<?php

namespace Tests\Support;

use App\Chain\ChainClient;
use App\Chain\Hex;
use App\Chain\Log;
use Closure;

/** An in-memory chain: tests mine blocks, emit lottery events and reorganise at will. */
final class FakeChain implements ChainClient
{
    public const LOTTERY = '0x00000000000000000000000000000000000000aa';

    /** @var array<int, array{hash: string, timestamp: int}> */
    public array $blocks = [0 => ['hash' => '0xgenesis', 'timestamp' => 1_000_000]];

    /** @var list<Log> */
    public array $logs = [];

    /** @var list<array{to: string, data: string}> transactions sent, decoded from the raw form */
    public array $sent = [];

    /** @var array<string, bool> tx hash => mined */
    public array $mined = [];

    /** Answers eth_call: fn (string $to, string $data): string */
    public ?Closure $calls = null;

    private int $fork = 0;

    public function chainId(): int
    {
        return 31337;
    }

    public function blockNumber(): int
    {
        return array_key_last($this->blocks);
    }

    public function now(): int
    {
        return $this->blocks[$this->blockNumber()]['timestamp'];
    }

    public function block(int $number): ?array
    {
        $block = $this->blocks[$number] ?? null;

        return $block ? ['number' => $number, ...$block] : null;
    }

    /** Mines blocks, `$seconds` apart. */
    public function mine(int $blocks = 1, int $seconds = 1): int
    {
        for ($i = 0; $i < $blocks; $i++) {
            $number = $this->blockNumber() + 1;
            $this->blocks[$number] = ['hash' => "0xblock{$number}f{$this->fork}", 'timestamp' => $this->now() + $seconds];
        }
        foreach ($this->mined as $hash => $done) {
            $this->mined[$hash] = true;
        }

        return $this->blockNumber();
    }

    public function warpTo(int $timestamp): int
    {
        return $this->mine(1, max(1, $timestamp - $this->now()));
    }

    /**
     * Mines a block with one lottery event.
     *
     * @param  list<int|string>  $indexed  indexed arguments (ints, or addresses/bytes32 as hex)
     * @param  list<int|string>  $data  non-indexed arguments
     */
    public function emit(string $signature, array $indexed = [], array $data = [], bool $sameBlock = false): Log
    {
        $block = $sameBlock ? $this->blockNumber() : $this->mine();
        $word = fn (int|string $value) => '0x'.(is_int($value) || ! str_starts_with($value, '0x')
            ? Hex::word((string) $value, 'uint256')
            : str_pad(Hex::strip($value), 64, '0', STR_PAD_LEFT));
        $log = new Log(
            address: self::LOTTERY,
            topics: [Hex::keccak($signature), ...array_map($word, $indexed)],
            data: '0x'.implode('', array_map(fn ($value) => Hex::strip($word($value)), $data)),
            blockNumber: $block,
            blockHash: $this->blocks[$block]['hash'],
            txHash: Hex::keccak("tx{$block}-".count($this->logs)."-f{$this->fork}"),
            logIndex: count(array_filter($this->logs, fn (Log $log) => $log->blockNumber === $block)),
        );
        $this->logs[] = $log;

        return $log;
    }

    /** Replaces the last `$depth` blocks with new, empty ones. */
    public function reorg(int $depth): void
    {
        $this->fork++;
        $first = $this->blockNumber() - $depth + 1;
        $this->logs = array_values(array_filter($this->logs, fn (Log $log) => $log->blockNumber < $first));
        foreach (range($first, $this->blockNumber()) as $number) {
            $this->blocks[$number]['hash'] = "0xblock{$number}f{$this->fork}";
        }
    }

    public function logs(string $address, int $fromBlock, int $toBlock): array
    {
        return array_values(array_filter(
            $this->logs,
            fn (Log $log) => $log->address === $address && $log->blockNumber >= $fromBlock && $log->blockNumber <= $toBlock,
        ));
    }

    public function call(string $to, string $data): string
    {
        return $this->calls ? ($this->calls)($to, $data) : '0x'.str_repeat('0', 64);
    }

    public function transactionCount(string $address): int
    {
        return count($this->sent);
    }

    public function gasPrice(): int
    {
        return 1_000_000_000;
    }

    public function sendRawTransaction(string $raw): string
    {
        $hash = Hex::keccak($raw);
        $this->sent[] = self::decodeRaw($raw);
        $this->mined[$hash] = false;

        return $hash;
    }

    public function receipt(string $txHash): ?array
    {
        return ($this->mined[$txHash] ?? false) ? ['status' => true, 'blockNumber' => $this->blockNumber()] : null;
    }

    /** The recipient and calldata of a signed legacy transaction (RLP list: nonce, gasPrice, gas, to, value, data, …). */
    private static function decodeRaw(string $raw): array
    {
        $bytes = (string) hex2bin(Hex::strip($raw));
        $pos = 0;
        $read = function () use ($bytes, &$pos): string {
            $prefix = ord($bytes[$pos]);
            if ($prefix < 0x80) {
                return $bytes[$pos++];
            }
            if ($prefix <= 0xB7) {
                $length = $prefix - 0x80;
                $pos++;
            } else {
                $lengthOfLength = $prefix - 0xB7;
                $length = (int) hexdec(bin2hex(substr($bytes, $pos + 1, $lengthOfLength)));
                $pos += 1 + $lengthOfLength;
            }
            $value = substr($bytes, $pos, $length);
            $pos += $length;

            return $value;
        };
        $prefix = ord($bytes[0]);
        $pos = $prefix <= 0xF7 ? 1 : 1 + ($prefix - 0xF7);
        $fields = [];
        for ($i = 0; $i < 6; $i++) {
            $fields[] = $read();
        }

        return ['to' => '0x'.bin2hex($fields[3]), 'data' => '0x'.bin2hex($fields[5])];
    }
}
