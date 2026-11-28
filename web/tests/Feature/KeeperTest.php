<?php

use App\Lottery\HashChain;
use App\Lottery\Keeper;
use App\Lottery\LotteryContract;

/** A keeper over the fakes, with a five-link hash chain the lottery is committed to. */
function keeper(): array
{
    [$chain, $lottery] = fakeChain();
    $seed = '0x'.str_repeat('3', 64);
    config(['lottery.draw_seed' => $seed, 'lottery.chain_length' => 5]);
    $links = new HashChain($seed, 5);
    $lottery->commitment = $links->tip();
    app()->forgetInstance(Keeper::class);

    return [$chain, $lottery, app(Keeper::class), $links];
}

it('waits while the round is still taking tickets', function () {
    [$chain, $lottery, $keeper] = keeper();
    $chain->warpTo($lottery->start + 100);

    expect($keeper->tick())->toBeNull()->and($chain->sent)->toBe([]);
});

it('closes the round once its time is up', function () {
    [$chain, $lottery, $keeper] = keeper();
    $chain->warpTo($lottery->start + $lottery->roundLength);

    expect($keeper->tick())->toStartWith('close round 0')
        ->and($chain->sent[0]['data'])->toBe(LotteryContract::closeCall());
});

it('does not repeat a step while its transaction is unmined', function () {
    [$chain, $lottery, $keeper] = keeper();
    $chain->warpTo($lottery->start + $lottery->roundLength);
    $keeper->tick();
    expect($keeper->tick())->toBeNull()->and($chain->sent)->toHaveCount(1);

    $chain->mine(); // mined, but the fake lottery still says the round is open
    $keeper->tick();
    expect($chain->sent)->toHaveCount(2);
});

it('draws with the next link once the target block is mined', function () {
    [$chain, $lottery, $keeper, $links] = keeper();
    $chain->warpTo($lottery->start + $lottery->roundLength);
    $lottery->rounds[0] = ['status' => LotteryContract::CLOSED, 'target_block' => $chain->blockNumber() + 1, 'total_tickets' => 10, 'pool' => '0'];

    $chain->mine();
    expect($keeper->tick())->toBeNull(); // the target block itself: its hash is not readable yet

    $chain->mine();
    expect($keeper->tick())->toStartWith('draw round 0')
        ->and($chain->sent[0]['data'])->toBe(LotteryContract::drawCall($links->secretFor($links->tip())));
});

it('voids a round whose target block hash has expired', function () {
    [$chain, $lottery, $keeper] = keeper();
    $lottery->rounds[0] = ['status' => LotteryContract::CLOSED, 'target_block' => 2, 'total_tickets' => 10, 'pool' => '0'];
    $chain->mine(2 + 256);
    expect($keeper->tick())->toStartWith('draw');

    [$chain, $lottery, $keeper] = keeper();
    $lottery->rounds[0] = ['status' => LotteryContract::CLOSED, 'target_block' => 2, 'total_tickets' => 10, 'pool' => '0'];
    $chain->mine(2 + 257);
    expect($keeper->tick())->toStartWith('void round 0')
        ->and($chain->sent[0]['data'])->toBe(LotteryContract::voidCall());
});

it('does not draw with a commitment that is not on its chain', function () {
    [$chain, $lottery, $keeper] = keeper();
    $lottery->commitment = '0x'.str_repeat('9', 64);
    $lottery->rounds[0] = ['status' => LotteryContract::CLOSED, 'target_block' => 1, 'total_tickets' => 10, 'pool' => '0'];
    $chain->mine(3);

    expect($keeper->tick())->toContain('not on this keeper')->and($chain->sent)->toBe([]);
});
