<?php

use Illuminate\Support\Facades\DB;

it('records each event once, with its block time', function () {
    [$chain, $lottery] = fakeChain();
    $chain->warpTo($lottery->start + 10);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(1)], [0, 25]);
    $chain->emit('RoundFunded(uint256,address,uint256)', [0, holder(9)], ['1000000000']);
    index();
    index(); // replaying is harmless

    expect(DB::table('ticket_claims')->count())->toBe(1)
        ->and(DB::table('ticket_claims')->first())->toMatchArray(['round' => 0, 'holder' => holder(1), 'count' => 25])
        ->and((int) DB::table('ticket_claims')->value('block_time'))->toBe($lottery->start + 11)
        ->and((string) DB::table('round_fundings')->value('amount'))->toBe('1000000000');
});

it('undoes events from blocks replaced by a reorganisation', function () {
    [$chain, $lottery] = fakeChain();
    $chain->warpTo($lottery->start + 10);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(1)], [0, 25]);
    $chain->mine(3);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(2)], [25, 10]);
    index();
    expect(DB::table('ticket_claims')->count())->toBe(2);

    $chain->reorg(2);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(3)], [25, 4]);
    index();

    expect(DB::table('ticket_claims')->orderBy('first_ticket')->pluck('holder')->all())->toBe([holder(1), holder(3)]);
});

it('finds events in new blocks of a fork that replaced blocks without events', function () {
    [$chain, $lottery] = fakeChain();
    $chain->warpTo($lottery->start + 10);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(1)], [0, 25]);
    $chain->mine(5);
    index(); // remembers the event's block and the last block, nothing in between

    // The fork starts three blocks back: the blocks it replaces had no events, the new ones do.
    $chain->reorg(3);
    $chain->blocks = array_slice($chain->blocks, 0, $chain->blockNumber() - 2, true);
    $chain->emit('TicketsClaimed(uint256,address,uint256,uint256)', [0, holder(2)], [25, 10]);
    $chain->mine(3);
    index();

    expect(DB::table('ticket_claims')->orderBy('first_ticket')->pluck('holder')->all())->toBe([holder(1), holder(2)]);
});

it('keeps only recent block hashes', function () {
    [$chain] = fakeChain();
    config(['lottery.reorg_depth' => 5, 'lottery.blocks_per_scan' => 10]);
    $chain->mine(40);
    index();

    expect(DB::table('scanned_blocks')->min('number'))->toBeGreaterThanOrEqual(30);
});
