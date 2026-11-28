<?php

namespace App\Chain;

/** One event log, as returned by eth_getLogs. */
final readonly class Log
{
    /** @param list<string> $topics */
    public function __construct(
        public string $address,
        public array $topics,
        public string $data,
        public int $blockNumber,
        public string $blockHash,
        public string $txHash,
        public int $logIndex,
    ) {}

    /** The data field split into 32-byte words, without 0x. @return list<string> */
    public function words(): array
    {
        $data = Hex::strip($this->data);

        return $data === '' ? [] : str_split($data, 64);
    }
}
