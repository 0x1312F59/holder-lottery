<?php

namespace App\Lottery;

use App\Chain\ChainClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log as Logger;

/**
 * Copies the lottery's events from the chain into the event tables. One call to tick() does
 * one pass:
 *
 *  1. Detect reorganisations: compare the hashes of recently scanned blocks with the chain.
 *     If one changed, delete every row from that block on and rescan from there.
 *  2. Read the lottery's logs for the next range of blocks and insert one row per event.
 *
 * Nothing is ever updated in place, so there is no state to repair after a reorganisation.
 */
final class LotteryIndexer
{
    public function __construct(
        private readonly ChainClient $chain,
        private readonly EventDecoder $decoder,
    ) {}

    /** @return array{head: int, scanned_to: int, reorg_from: int|null, events: int} */
    public function tick(): array
    {
        $head = $this->chain->blockNumber();
        $last = $this->lastScannedBlock();

        $fork = $this->findReorg();
        if ($fork !== null) {
            $this->rollBack($fork);
            $last = min($last, $fork - 1);
        }

        $events = 0;
        if ($head > $last) {
            $to = min($head, $last + config('lottery.blocks_per_scan'));
            $events = $this->scan($last + 1, $to);
            $last = $this->lastScannedBlock();
        }

        return ['head' => $head, 'scanned_to' => $last, 'reorg_from' => $fork, 'events' => $events];
    }

    public function lastScannedBlock(): int
    {
        $state = DB::table('indexer_state')->where('id', 1)->first();

        return $state ? (int) $state->last_block : config('lottery.start_block') - 1;
    }

    private function saveLastScannedBlock(int $block): void
    {
        DB::table('indexer_state')->updateOrInsert(['id' => 1], ['last_block' => $block, 'updated_at' => now()]);
    }

    /**
     * The first block to rescan after a reorganisation, or null if there was none: the block
     * after the highest scanned block whose hash still matches. Blocks without events are not
     * remembered, so the fork itself may lie anywhere after that block.
     */
    private function findReorg(): ?int
    {
        $changed = false;
        foreach (DB::table('scanned_blocks')->orderByDesc('number')->get() as $block) {
            if (($this->chain->block((int) $block->number)['hash'] ?? null) === $block->hash) {
                return $changed ? (int) $block->number + 1 : null;
            }
            $changed = true; // everything below an unchanged block is unchanged too
        }

        return $changed ? config('lottery.start_block') : null;
    }

    private function rollBack(int $fromBlock): void
    {
        Logger::warning("reorganisation detected: discarding events from block {$fromBlock}");
        DB::transaction(function () use ($fromBlock) {
            foreach (EventDecoder::TABLES as $table) {
                DB::table($table)->where('block_number', '>=', $fromBlock)->delete();
            }
            DB::table('scanned_blocks')->where('number', '>=', $fromBlock)->delete();
            $this->saveLastScannedBlock($fromBlock - 1);
        });
    }

    private function scan(int $from, int $to): int
    {
        $logs = $this->chain->logs(config('lottery.address'), $from, $to);
        $blocks = [];
        foreach ([$to, ...array_map(fn ($log) => $log->blockNumber, $logs)] as $number) {
            $blocks[$number] ??= $this->chain->block($number);
        }
        foreach ($logs as $log) {
            if (($blocks[$log->blockNumber]['hash'] ?? null) !== $log->blockHash) {
                return 0; // a block was replaced while reading: try the range again next pass
            }
        }
        $count = 0;

        DB::transaction(function () use ($logs, $blocks, $to, &$count) {
            foreach ($logs as $log) {
                $decoded = $this->decoder->decode($log);
                $block = $blocks[$log->blockNumber];
                if ($decoded === null) {
                    continue; // an event the app does not index, such as OwnershipTransferred
                }
                [$table, $columns] = $decoded;
                $count += DB::table($table)->insertOrIgnore([
                    ...$columns,
                    'tx_hash' => $log->txHash,
                    'log_index' => $log->logIndex,
                    'block_number' => $log->blockNumber,
                    'block_time' => $block['timestamp'],
                ]);
            }
            foreach ($blocks as $number => $block) {
                if ($block !== null) {
                    DB::table('scanned_blocks')->updateOrInsert(
                        ['number' => $number], ['hash' => $block['hash'], 'timestamp' => $block['timestamp']],
                    );
                }
            }
            DB::table('scanned_blocks')->where('number', '<', $to - config('lottery.reorg_depth'))->delete();
            $this->saveLastScannedBlock($to);
        });

        return $count;
    }
}
