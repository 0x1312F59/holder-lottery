<?php

use App\Chain\ChainClient;
use App\Chain\Hex;
use App\Lottery\DrawMath;
use App\Lottery\LotteryIndexer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeChain;
use Tests\Support\FakeLottery;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/** Points the app at a fresh in-memory chain and lottery; returns both. @return array{0: FakeChain, 1: FakeLottery} */
function fakeChain(): array
{
    $chain = new FakeChain;
    $lottery = new FakeLottery($chain);
    app()->instance(ChainClient::class, $chain);
    config([
        'lottery.chain_id' => 31337,
        'lottery.address' => FakeChain::LOTTERY,
        'lottery.hold_token.address' => FakeLottery::HOLD,
        'lottery.prize_token.address' => '0x00000000000000000000000000000000000000cc',
        'lottery.start_block' => 1,
        'lottery.initial_commitment' => '0x'.str_repeat('0', 63).'1',
        'lottery.keeper_private_key' => '0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d',
        'lottery.demo' => false,
    ]);

    return [$chain, $lottery];
}

/** Addresses for test holders. */
function holder(int $n): string
{
    return '0x'.str_pad(dechex(0xA000 + $n), 40, '0', STR_PAD_LEFT);
}

/** Runs the indexer until it has caught up with the fake chain. */
function index(): void
{
    $indexer = app(LotteryIndexer::class);
    do {
        $result = $indexer->tick();
    } while ($result['scanned_to'] < $result['head']);
}

/**
 * Emits the events of one complete round the way the contract would: funding, claims, close,
 * and a draw whose winners follow from the seed. Returns the secret it revealed.
 *
 * @param  array<string, int>  $claims  holder => tickets, in claim order
 */
function playRound(FakeChain $chain, FakeLottery $lottery, int $round, array $claims, string $pool, string $secret): string
{
    $chain->emit('RoundFunded(uint256,address,uint256)', [$round, holder(99)], [$pool]);
    $chain->warpTo($lottery->start + $round * $lottery->roundLength + 60);
    $first = 0;
    $ranges = [];
    foreach ($claims as $holder => $count) {
        $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [$round, $holder], [$first, $count]);
        $ranges[] = [$holder, $first, $count];
        $first += $count;
    }
    $chain->warpTo($lottery->start + ($round + 1) * $lottery->roundLength);
    $close = $chain->emit('RoundClosed(uint256,uint256,uint256)', [$round], [$first, $chain->blockNumber() + 1]);
    $chain->mine(2);
    $targetHash = $chain->blocks[$close->blockNumber + 1]['hash'];
    $targetHash = Hex::keccak($targetHash); // a 32-byte stand-in for the block hash
    $seed = DrawMath::seed($secret, $targetHash, $round);
    $chain->emit('RoundDrawn(uint256,bytes32,bytes32,bytes32)', [$round], [$secret, $targetHash, $seed]);
    foreach (DrawMath::prizes($pool, $lottery->tiers) as $tier => $prize) {
        $ticket = DrawMath::winningTicket($seed, $tier, $first);
        $winner = collect($ranges)->first(fn ($range) => $ticket >= $range[1] && $ticket < $range[1] + $range[2])[0];
        $chain->emit('WinnerDrawn(uint256,uint256,address,uint256,uint256)', [$round, $tier, $winner], [$ticket, $prize], sameBlock: true);
    }
    $lottery->nextRound = $round + 1;

    return $secret;
}
